<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Providers\Mailchimp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Modules\Newsletter\Application\DTOs\ConnectionCheckResultDTO;
use Modules\Newsletter\Application\Services\NewsletterProviderInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Enums\SubscribeOutcome;
use Modules\Newsletter\Domain\Enums\SubscriptionStatus;
use Modules\Newsletter\Domain\Exceptions\NewsletterProviderException;
use Modules\Newsletter\Domain\ValueObjects\MailchimpListId;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Support\SubscriberFingerprint;
use SensitiveParameter;
use Throwable;

/**
 * The newsletter list in Mailchimp, through the Marketing API v3 and Laravel's HTTP client.
 *
 * Members are addressed by the MD5 of their lowercase address. Joining reads the member first and
 * then writes it with PUT, so each previous state gets what it needs: new → pending (Mailchimp
 * emails the confirmation), unsubscribed or archived → pending again (the confirmation is sent
 * again), subscribed or pending → nothing, cleaned (bounced) → nothing, since the API cannot
 * bring it back.
 *
 * Addresses and names are #[SensitiveParameter], so stack traces (which print arguments where
 * zend.exception_ignore_args is off) never show them. MailchimpClient sends every request and
 * decides what is logged.
 */
final readonly class MailchimpProvider implements NewsletterProviderInterface
{
    /** The most lists Mailchimp returns in one page */
    private const int LIST_PAGE_SIZE = 1000;

    /** Not in its documentation: SubscribeToNewsletterJob also knows the ones deleted lately */
    private const string DELETED_FOR_GOOD = 'Forgotten Email Not Subscribed';

    /** Statuses a member can be put back to pending from */
    private const array REACTIVABLE = ['unsubscribed', 'archived', 'transactional'];

    public function __construct(
        private MailchimpClient $client,
        private ?string $listId,
    ) {}

    public function subscribe(#[SensitiveParameter] string $email, #[SensitiveParameter] ?string $name = null): SubscribeOutcome
    {
        $listId = $this->listOrFail('subscribe');
        $hash = SubscriberHash::fromEmail($email);
        $current = $this->memberStatus($listId, $hash, 'subscribe');

        if ($current === 'subscribed' || $current === 'pending') {
            return SubscribeOutcome::AlreadyActive;
        }

        if ($current === 'cleaned') {
            Log::info('Newsletter: a bounced address asked to join again; Mailchimp does not let it back', [
                'subscriber' => SubscriberFingerprint::forLog($hash),
            ]);

            return SubscribeOutcome::NotReactivable;
        }

        // A status this module does not know: better nothing than a wrong change
        if ($current !== null && ! in_array($current, self::REACTIVABLE, true)) {
            throw $this->client->failure(ConnectionFailure::RequestFailed, 'subscribe', $hash, title: 'Unknown member status');
        }

        $body = ['email_address' => trim($email), 'status_if_new' => 'pending'];

        // Only for a member that exists: on a new one, "status" would also put back to pending a
        // member created in the meantime
        if ($current !== null) {
            $body['status'] = 'pending';
        }

        $name = trim($name ?? '');
        // A member that comes back without a name keeps none: the one there may be an account name (#49)
        $clearsName = $name === '' && $current !== null;

        if ($name !== '' || $clearsName) {
            $body['merge_fields'] = ['FNAME' => mb_substr($name, 0, 100)];
        }

        $response = $this->put($listId, $hash, $body, skipMergeValidation: $clearsName);

        // Its documentation does not say what it makes of an empty value, so nobody is left out over it
        if ($clearsName && $response->status() === 400 && $this->client->title($response) !== self::DELETED_FOR_GOOD) {
            Log::warning('Newsletter: Mailchimp did not take away the name of a member that came back without one', [
                'subscriber' => SubscriberFingerprint::forLog($hash),
                'title' => $this->client->title($response),
            ]);
            unset($body['merge_fields']);
            $response = $this->put($listId, $hash, $body, skipMergeValidation: true);
        }

        if ($response->status() === 400 && $this->client->title($response) === self::DELETED_FOR_GOOD) {
            Log::info('Newsletter: an address deleted for good asked to join again; Mailchimp only takes it back through its own form', [
                'subscriber' => SubscriberFingerprint::forLog($hash),
            ]);

            return SubscribeOutcome::DeletedForGood;
        }

        if ($response->status() === 400) {
            Log::warning('Newsletter: Mailchimp refused the address', [
                'subscriber' => SubscriberFingerprint::forLog($hash),
                'title' => $this->client->title($response),
            ]);

            return SubscribeOutcome::Rejected;
        }

        $this->client->assertSuccessful($response, 'subscribe', $hash);

        return SubscribeOutcome::ConfirmationRequested;
    }

    public function status(#[SensitiveParameter] string $email): SubscriptionStatus
    {
        $listId = $this->listOrFail('status');

        return match ($this->memberStatus($listId, SubscriberHash::fromEmail($email), 'status')) {
            null, 'transactional' => SubscriptionStatus::NotFound,
            'subscribed' => SubscriptionStatus::Subscribed,
            'pending' => SubscriptionStatus::Pending,
            // Bounced: subscribe() cannot bring it back, so it must not be offered
            'cleaned' => SubscriptionStatus::Blocked,
            default => SubscriptionStatus::Unsubscribed,
        };
    }

    public function unsubscribe(#[SensitiveParameter] string $email): void
    {
        $listId = $this->listOrFail('unsubscribe');
        $hash = SubscriberHash::fromEmail($email);
        $current = $this->memberStatus($listId, $hash, 'unsubscribe');

        if ($current !== 'subscribed' && $current !== 'pending') {
            return;
        }

        $response = $this->client->send('unsubscribe', $hash, fn (PendingRequest $request): Response => $request->patch(
            $this->memberPath($listId, $hash),
            ['status' => 'unsubscribed'],
        ));

        // Deleted in the meantime: nothing left to unsubscribe
        if ($response->status() !== 404) {
            $this->client->assertSuccessful($response, 'unsubscribe', $hash);
        }
    }

    public function checkConnection(): ConnectionCheckResultDTO
    {
        try {
            return $this->checkOrFail();
        } catch (NewsletterProviderException $e) {
            return new ConnectionCheckResultDTO($e->failure);
        } catch (Throwable $e) {
            // Never thrown on: a caller that records the check (saving, the daily check) would keep
            // the previous "ok". The class only: messages may carry request details
            Log::warning('Newsletter: the Mailchimp connection check failed unexpectedly', ['exception' => $e::class]);

            return new ConnectionCheckResultDTO(ConnectionFailure::RequestFailed);
        }
    }

    private function checkOrFail(): ConnectionCheckResultDTO
    {
        $this->client->assertNotImpersonating('check connection');

        $response = $this->client->send('check connection', null, fn (PendingRequest $request): Response => $request->get('/lists', [
            'fields' => 'lists.id,lists.name,lists.subscribe_url_long',
            'count' => self::LIST_PAGE_SIZE,
        ]));

        // A 404 on the lists themselves is not a missing list: something else is wrong
        if ($response->status() === 404) {
            throw $this->client->failure(ConnectionFailure::RequestFailed, 'check connection', null, 404);
        }

        $this->client->assertSuccessful($response, 'check connection', null);

        $lists = $this->lists($response);

        if ($this->listId === null || ! array_key_exists($this->listId, $lists)) {
            return new ConnectionCheckResultDTO(ConnectionFailure::ListNotFound, $lists);
        }

        return new ConnectionCheckResultDTO(null, $lists, $this->signupUrl($response));
    }

    /**
     * Mailchimp's own form for the list. It goes into the site's pages, so only a plain https address.
     */
    private function signupUrl(Response $response): ?string
    {
        foreach ((array) $response->json('lists') as $item) {
            $url = is_array($item) && ($item['id'] ?? null) === $this->listId ? $item['subscribe_url_long'] ?? null : null;

            if (is_string($url)) {
                return $this->isPlainHttps($url) ? $url : null;
            }
        }

        return null;
    }

    private function isPlainHttps(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? null) === 'https' && isset($parts['host'])
            && ! isset($parts['user']) && filter_var($url, FILTER_VALIDATE_URL) !== false && strlen($url) <= 2048;
    }

    /**
     * The member's status, or null when the list has no such member.
     */
    private function memberStatus(string $listId, SubscriberHash $hash, string $operation): ?string
    {
        $response = $this->client->send($operation, $hash, fn (PendingRequest $request): Response => $request->get($this->memberPath($listId, $hash)));

        if ($response->status() === 404) {
            return null;
        }

        $this->client->assertSuccessful($response, $operation, $hash);

        $status = $response->json('status');

        if (! is_string($status) || $status === '') {
            throw $this->client->failure(ConnectionFailure::RequestFailed, $operation, $hash, $response->status());
        }

        return $status;
    }

    private function listOrFail(string $operation): string
    {
        $this->client->assertNotImpersonating($operation);

        if ($this->listId === null) {
            throw NewsletterProviderException::because(ConnectionFailure::NotConfigured, $operation);
        }

        return $this->listId;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  bool  $skipMergeValidation  takes the member although a field the list requires has no value
     */
    private function put(string $listId, SubscriberHash $hash, #[SensitiveParameter] array $body, bool $skipMergeValidation): Response
    {
        $path = $this->memberPath($listId, $hash).($skipMergeValidation ? '?skip_merge_validation=true' : '');

        return $this->client->send('subscribe', $hash, static fn (PendingRequest $request): Response => $request->put($path, $body));
    }

    private function memberPath(string $listId, SubscriberHash $hash): string
    {
        return '/lists/'.$listId.'/members/'.$hash->value();
    }

    /**
     * @return array<string, string> id => name
     */
    private function lists(Response $response): array
    {
        $lists = [];
        $items = $response->json('lists');

        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_array($item) || ! MailchimpListId::isWellFormed($item['id'] ?? null)) {
                continue;
            }

            $name = $item['name'] ?? null;
            $lists[$item['id']] = is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 255) : $item['id'];
        }

        return $lists;
    }
}
