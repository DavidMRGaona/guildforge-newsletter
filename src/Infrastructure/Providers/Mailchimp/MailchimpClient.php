<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Providers\Mailchimp;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Exceptions\NewsletterProviderException;
use Modules\Newsletter\Domain\ValueObjects\MailchimpApiKey;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Support\SubscriberFingerprint;

/**
 * Every request to the Marketing API v3, with Laravel's HTTP client, and what its failures mean.
 *
 * Neither addresses nor response bodies (Mailchimp repeats the address in its error details) are
 * ever logged: only the subscriber's fingerprint, the operation, the HTTP status and Mailchimp's
 * title. Nothing leaves the site while an administrator is impersonating someone.
 */
final readonly class MailchimpClient
{
    public const int TIMEOUT_SECONDS = 5;

    public const int CONNECT_TIMEOUT_SECONDS = 3;

    /** Mailchimp ignores the user name of basic authentication; the key is the password */
    private const string AUTH_USER = 'guildforge';

    public function __construct(
        private ImpersonationContextInterface $impersonation,
        private MailchimpApiKey $apiKey,
    ) {}

    /**
     * @param  Closure(PendingRequest): Response  $call
     *
     * @throws NewsletterProviderException when it cannot be sent; the answer's status is the caller's
     */
    public function send(string $operation, ?SubscriberHash $hash, Closure $call, int $timeoutSeconds = self::TIMEOUT_SECONDS): Response
    {
        $this->assertNotImpersonating($operation);

        try {
            return $call(
                Http::baseUrl($this->apiKey->baseUrl())
                    ->withBasicAuth(self::AUTH_USER, $this->apiKey->value())
                    ->acceptJson()
                    ->asJson()
                    // Mailchimp never redirects: whatever is on the other side did not do what was asked
                    ->withoutRedirecting()
                    ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $timeoutSeconds))
                    ->timeout($timeoutSeconds),
            );
        } catch (ConnectionException) {
            throw $this->failure(ConnectionFailure::Unreachable, $operation, $hash);
        }
    }

    public function assertSuccessful(Response $response, string $operation, ?SubscriberHash $hash): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();

        $failure = match (true) {
            // At very high volumes Mailchimp answers 403 with no JSON body: a limit, not the key
            $status === 403 && ! is_array($response->json()) => ConnectionFailure::Unreachable,
            $status === 401, $status === 403 => ConnectionFailure::InvalidApiKey,
            $status === 404 => ConnectionFailure::ListNotFound,
            $status === 429, $status >= 500 => ConnectionFailure::Unreachable,
            default => ConnectionFailure::RequestFailed,
        };

        throw $this->failure($failure, $operation, $hash, $status, $this->title($response));
    }

    public function failure(
        ConnectionFailure $failure,
        string $operation,
        ?SubscriberHash $hash,
        ?int $status = null,
        ?string $title = null,
    ): NewsletterProviderException {
        Log::warning('Newsletter: Mailchimp request failed', array_filter([
            'operation' => $operation,
            'failure' => $failure->value,
            'status' => $status,
            'title' => $title,
            'subscriber' => $hash instanceof SubscriberHash ? SubscriberFingerprint::forLog($hash) : null,
        ], static fn (mixed $value): bool => $value !== null));

        return NewsletterProviderException::because($failure, $operation, $status);
    }

    public function assertNotImpersonating(string $operation): void
    {
        // Mailchimp is outside the rolled back transaction of an impersonation (core#569)
        if ($this->impersonation->isActive()) {
            throw NewsletterProviderException::because(ConnectionFailure::Impersonation, $operation);
        }
    }

    /**
     * Mailchimp's short error title ("Member Exists", "API Key Invalid"). The detail is never
     * read: it often repeats the address.
     */
    public function title(Response $response): ?string
    {
        $title = $response->json('title');

        return is_string($title) ? mb_substr($title, 0, 100) : null;
    }
}
