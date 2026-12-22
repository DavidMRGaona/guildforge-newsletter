<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Providers\Mailchimp;

use DateTimeImmutable;
use Exception;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Modules\Newsletter\Application\DTOs\SubscriberRecord;
use Modules\Newsletter\Application\DTOs\SubscriberStanding;
use Modules\Newsletter\Application\Services\SubscriberDataInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Enums\ErasureOutcome;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use SensitiveParameter;

/**
 * A subscriber of a Mailchimp list, read whole or permanently deleted.
 *
 * Mailchimp answers the same 404 for a member the list does not have and for a list that is not
 * there (another account's key, a deleted list), so a 404 is only believed after asking for the
 * list. Reading takes several requests, one after another (Mailchimp allows ten at once per user),
 * with SECONDS_FOR_A_RECORD for all of them: past it, it fails rather than keep a copy waiting.
 */
final readonly class MailchimpSubscriberData implements SubscriberDataInterface
{
    public const int SECONDS_FOR_A_RECORD = 30;

    public const int ACTIVITY_PAGE = 500;

    /** Pages of activity read at most: 5000 entries */
    public const int ACTIVITY_PAGES = 10;

    private const int PAGE = 1000;

    /** Single values of the member, as they are named in the record */
    private const array TEXTS = [
        'email_address' => 'email',
        'unsubscribe_reason' => 'unsubscribe_reason',
        'ip_signup' => 'signup_ip',
        'ip_opt' => 'confirmation_ip',
        'language' => 'language',
        'email_client' => 'email_client',
        'email_type' => 'email_type',
        'source' => 'source',
        'sms_phone_number' => 'phone',
        'sms_subscription_status' => 'phone_status',
        'location.country_code' => 'country',
        'location.region' => 'region',
        'location.timezone' => 'timezone',
    ];

    private const array INSTANTS = [
        'date_added' => 'added_at',
        'sms_subscription_last_updated' => 'phone_changed_at',
        'timestamp_signup' => 'signup_at',
        'timestamp_opt' => 'confirmed_at',
        'last_changed' => 'changed_at',
    ];

    /** What an activity says about the person, never who of the association did it */
    private const array ACTIVITY_DETAILS = [
        'campaign_title' => 'campaign',
        'link_clicked' => 'link',
        'bounce_type' => 'bounce',
        'unsubscribe_reason' => 'reason',
        'marketing_permisson_text' => 'permission',
        'marketing_permission_text' => 'permission',
        'outreach_title' => 'origin',
        'store_name' => 'store',
        'signup_category' => 'origin',
        'order_id' => 'order',
        'order_total' => 'total',
        'event_name' => 'event',
        'survey_title' => 'survey',
    ];

    public function __construct(
        private MailchimpClient $client,
    ) {}

    public function record(string $listId, #[SensitiveParameter] SubscriberHash $subscriber): ?SubscriberRecord
    {
        $deadline = Carbon::now()->addSeconds(self::SECONDS_FOR_A_RECORD);
        $member = $this->member('read subscriber', $listId, $subscriber, $deadline);

        if ($member === null) {
            return null;
        }

        $status = $member['status'] ?? null;

        if (! is_string($status) || $status === '') {
            throw $this->client->failure(ConnectionFailure::RequestFailed, 'read subscriber', $subscriber);
        }

        [$activity, $cut] = $this->activity($listId, $subscriber, $deadline);

        return new SubscriberRecord(
            status: $status,
            facts: $this->facts($member),
            fields: $this->fields($member, $listId, $subscriber, $deadline),
            tags: $this->tags($member, $listId, $subscriber, $deadline),
            groups: $this->groups($member, $listId, $subscriber, $deadline),
            permissions: $this->permissions($member),
            notes: $this->notes($listId, $subscriber, $deadline),
            activity: $activity,
            activityCut: $cut,
        );
    }

    public function standing(string $listId, #[SensitiveParameter] SubscriberHash $subscriber): ?SubscriberStanding
    {
        return $this->standingFor('find subscriber', $listId, $subscriber);
    }

    public function erase(string $listId, #[SensitiveParameter] SubscriberHash $subscriber, int $askedMs): ErasureOutcome
    {
        $operation = 'erase subscriber';
        $standing = $this->standingFor($operation, $listId, $subscriber);

        if (! $standing instanceof SubscriberStanding) {
            return ErasureOutcome::Deleted;
        }

        if ($standing->signedUpAfter($askedMs)) {
            return ErasureOutcome::SignedUpAgain;
        }

        $path = $this->memberPath($listId, $subscriber);
        $response = $this->client->send(
            $operation,
            $subscriber,
            static fn (PendingRequest $request): Response => $request->withBody('{}', 'application/json')->post($path.'/actions/delete-permanent'),
        );

        if ($response->status() === 404) {
            // Erased by somebody else in between, unless it is the list that is gone
            $this->assertListExists($operation, $listId, $subscriber);

            return ErasureOutcome::Deleted;
        }

        $this->client->assertSuccessful($response, $operation, $subscriber);

        // The one answer Mailchimp documents for it: any other 2xx (a proxy, a job accepted for
        // later) proves nothing
        if ($response->status() !== 204) {
            throw $this->client->failure(ConnectionFailure::RequestFailed, $operation, $subscriber, $response->status());
        }

        return ErasureOutcome::Deleted;
    }

    private function standingFor(string $operation, string $listId, SubscriberHash $subscriber): ?SubscriberStanding
    {
        $member = $this->member($operation, $listId, $subscriber);

        if ($member === null) {
            return null;
        }

        // Asked for, or confirmed: the later of the two
        $dates = array_filter([$this->instant($member['timestamp_signup'] ?? null), $this->instant($member['timestamp_opt'] ?? null)]);

        return new SubscriberStanding($this->text($member['status'] ?? null) ?? '', $dates === [] ? null : max($dates));
    }

    /**
     * @return array<mixed>|null Null when the list exists and does not have them
     */
    private function member(string $operation, string $listId, SubscriberHash $subscriber, ?Carbon $deadline = null): ?array
    {
        $path = $this->memberPath($listId, $subscriber);
        $response = $this->get($operation, $subscriber, $path, [], $deadline);

        if ($response->status() === 404) {
            $this->assertListExists($operation, $listId, $subscriber, $deadline);

            return null;
        }

        return $this->body($response, $operation, $subscriber);
    }

    private function assertListExists(string $operation, string $listId, SubscriberHash $subscriber, ?Carbon $deadline = null): void
    {
        $body = $this->body($this->get($operation, $subscriber, '/lists/'.$listId, ['fields' => 'id'], $deadline), $operation, $subscriber);

        if (($body['id'] ?? null) !== $listId) {
            throw $this->client->failure(ConnectionFailure::RequestFailed, $operation, $subscriber);
        }
    }

    /**
     * @param  array<mixed>  $member
     * @return array<string, string|int|float|bool|DateTimeImmutable>
     */
    private function facts(array $member): array
    {
        $facts = [];

        foreach (self::TEXTS as $path => $name) {
            $value = $this->text(data_get($member, $path));

            if ($value !== null) {
                $facts[$name] = $value;
            }
        }

        foreach (self::INSTANTS as $key => $name) {
            $instant = $this->instant($member[$key] ?? null);

            if ($instant instanceof DateTimeImmutable) {
                $facts[$name] = $instant;
            }
        }

        $latitude = data_get($member, 'location.latitude');
        $longitude = data_get($member, 'location.longitude');

        // Mailchimp says 0,0 when it knows none
        if (is_numeric($latitude) && is_numeric($longitude) && ((float) $latitude !== 0.0 || (float) $longitude !== 0.0)) {
            $facts['latitude'] = (float) $latitude;
            $facts['longitude'] = (float) $longitude;
        }

        foreach (['stats.avg_open_rate' => 'open_rate', 'stats.avg_click_rate' => 'click_rate'] as $path => $name) {
            $rate = data_get($member, $path);

            if (is_numeric($rate)) {
                $facts[$name] = (float) $rate;
            }
        }

        if (is_int($member['member_rating'] ?? null)) {
            $facts['rating'] = $member['member_rating'];
        }

        if (($member['vip'] ?? false) === true) {
            $facts['vip'] = true;
        }

        if (is_bool($member['consents_to_one_to_one_messaging'] ?? null)) {
            $facts['one_to_one'] = $member['consents_to_one_to_one_messaging'];
        }

        $orders = data_get($member, 'stats.ecommerce_data.number_of_orders');

        if (is_numeric($orders) && (int) $orders > 0) {
            $facts['orders'] = (int) $orders;
            $revenue = data_get($member, 'stats.ecommerce_data.total_revenue');

            if (is_numeric($revenue)) {
                $facts['orders_total'] = trim($revenue.' '.$this->text(data_get($member, 'stats.ecommerce_data.currency_code')));
            }
        }

        return $facts;
    }

    /**
     * @param  array<mixed>  $member
     * @return list<array{label: string, value: string}>
     */
    private function fields(array $member, string $listId, SubscriberHash $subscriber, Carbon $deadline): array
    {
        $values = [];

        foreach (is_array($member['merge_fields'] ?? null) ? $member['merge_fields'] : [] as $tag => $value) {
            // An address comes in parts
            $text = is_array($value)
                ? implode(', ', array_filter(array_map($this->text(...), array_values($value)), is_string(...)))
                : $this->text($value);

            if ($text !== null && $text !== '') {
                // PHP keeps a tag that is only digits as a number: paired, not as a key
                $values[] = [(string) $tag, $text];
            }
        }

        if ($values === []) {
            return [];
        }

        $names = [];

        foreach ($this->items('merge_fields', "/lists/{$listId}/merge-fields", $subscriber, $deadline) as $field) {
            $names[(string) $this->text($field['tag'] ?? null)] = $this->text($field['name'] ?? null);
        }

        $fields = [];

        foreach ($values as [$tag, $value]) {
            $fields[] = ['label' => $names[$tag] ?? $tag, 'value' => $value];
        }

        return $fields;
    }

    /**
     * The member carries 50 tags at most: with more, they are asked for apart.
     *
     * @param  array<mixed>  $member
     * @return list<string>
     */
    private function tags(array $member, string $listId, SubscriberHash $subscriber, Carbon $deadline): array
    {
        $tags = is_array($member['tags'] ?? null) ? $member['tags'] : [];

        if (is_numeric($member['tags_count'] ?? null) && (int) $member['tags_count'] > count($tags)) {
            $tags = $this->items('tags', $this->memberPath($listId, $subscriber).'/tags', $subscriber, $deadline);
        }

        return array_values(array_filter(
            array_map(fn (mixed $tag): ?string => $this->text(is_array($tag) ? $tag['name'] ?? null : null), $tags),
            is_string(...),
        ));
    }

    /**
     * The member carries only ids: the names are the list's. Empty when Mailchimp gives none.
     *
     * @param  array<mixed>  $member
     * @return list<array{category: string, name: string}>
     */
    private function groups(array $member, string $listId, SubscriberHash $subscriber, Carbon $deadline): array
    {
        $chosen = array_filter(is_array($member['interests'] ?? null) ? $member['interests'] : [], static fn (mixed $in): bool => $in === true);

        if ($chosen === []) {
            return [];
        }

        $groups = [];

        foreach ($this->items('categories', "/lists/{$listId}/interest-categories", $subscriber, $deadline) as $category) {
            $categoryId = $this->text($category['id'] ?? null);

            if ($categoryId === null || preg_match('/^[A-Za-z0-9]+$/', $categoryId) !== 1) {
                continue;
            }

            foreach ($this->items('interests', "/lists/{$listId}/interest-categories/{$categoryId}/interests", $subscriber, $deadline) as $interest) {
                $id = $this->text($interest['id'] ?? null);

                if ($id !== null && isset($chosen[$id])) {
                    $groups[] = ['category' => $this->text($category['title'] ?? null) ?? '', 'name' => $this->text($interest['name'] ?? null) ?? ''];
                    unset($chosen[$id]);
                }
            }

            if ($chosen === []) {
                return $groups;
            }
        }

        // Chosen and named nowhere: said all the same, never left out in silence
        return [...$groups, ...array_fill(0, count($chosen), ['category' => '', 'name' => ''])];
    }

    /**
     * @param  array<mixed>  $member
     * @return list<array{text: string, granted: bool}>
     */
    private function permissions(array $member): array
    {
        $permissions = [];

        foreach (is_array($member['marketing_permissions'] ?? null) ? $member['marketing_permissions'] : [] as $permission) {
            $text = is_array($permission) ? $this->text($permission['text'] ?? null) : null;

            if ($text !== null) {
                $permissions[] = ['text' => $text, 'granted' => ($permission['enabled'] ?? false) === true];
            }
        }

        return $permissions;
    }

    /**
     * @return list<array{text: string, written_at: ?DateTimeImmutable}>
     */
    private function notes(string $listId, SubscriberHash $subscriber, Carbon $deadline): array
    {
        $notes = [];

        foreach ($this->items('notes', $this->memberPath($listId, $subscriber).'/notes', $subscriber, $deadline) as $note) {
            $text = $this->text($note['note'] ?? null);

            if ($text !== null) {
                $notes[] = ['text' => $text, 'written_at' => $this->instant($note['created_at'] ?? null)];
            }
        }

        return $notes;
    }

    /**
     * @return array{list<array{type: string, at: ?DateTimeImmutable, details: array<string, string>}>, bool}
     */
    private function activity(string $listId, SubscriberHash $subscriber, Carbon $deadline): array
    {
        $activity = [];

        for ($page = 0; $page < self::ACTIVITY_PAGES; $page++) {
            $entries = $this->page('activity', $this->memberPath($listId, $subscriber).'/activity-feed', $subscriber, $deadline, self::ACTIVITY_PAGE, $page * self::ACTIVITY_PAGE);

            foreach ($entries as $entry) {
                $type = $this->text($entry['activity_type'] ?? null) ?? 'other';

                // Notes come whole from their own request
                if ($type !== 'note') {
                    $activity[] = ['type' => $type, 'at' => $this->instant($entry['created_at_timestamp'] ?? null), 'details' => $this->activityDetails($entry)];
                }
            }

            if (count($entries) < self::ACTIVITY_PAGE) {
                return [$activity, false];
            }
        }

        return [$activity, true];
    }

    /**
     * @param  array<mixed>  $entry
     * @return array<string, string>
     */
    private function activityDetails(array $entry): array
    {
        $details = [];

        foreach (self::ACTIVITY_DETAILS as $key => $name) {
            $value = $this->text($entry[$key] ?? null);

            if ($value !== null) {
                $details[$name] = $value;
            }
        }

        // A message of a conversation: only what the person wrote, never what they were answered
        $message = $this->text($entry['message_text'] ?? null);

        if ($message !== null && ($entry['is_user'] ?? null) === false) {
            $details['message'] = $message;
        }

        return $details;
    }

    /**
     * Every item of something short (the fields of a list, the notes of a member).
     *
     * @return list<array<mixed>>
     */
    private function items(string $key, string $path, SubscriberHash $subscriber, Carbon $deadline): array
    {
        $items = [];

        do {
            $page = $this->page($key, $path, $subscriber, $deadline, self::PAGE, count($items));
            $items = [...$items, ...$page];
        } while (count($page) === self::PAGE);

        return $items;
    }

    /**
     * @return list<array<mixed>>
     */
    private function page(string $key, string $path, SubscriberHash $subscriber, Carbon $deadline, int $count, int $offset): array
    {
        $response = $this->get('read subscriber', $subscriber, $path, ['count' => $count, 'offset' => $offset], $deadline);
        $items = $this->body($response, 'read subscriber', $subscriber)[$key] ?? null;

        if (! is_array($items) || ! array_all($items, static fn (mixed $item): bool => is_array($item))) {
            throw $this->client->failure(ConnectionFailure::RequestFailed, 'read subscriber', $subscriber, $response->status());
        }

        return array_values($items);
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function get(string $operation, SubscriberHash $subscriber, string $path, array $query, ?Carbon $deadline): Response
    {
        $seconds = MailchimpClient::TIMEOUT_SECONDS;

        if ($deadline instanceof Carbon) {
            $seconds = min($seconds, (int) ceil(Carbon::now()->diffInSeconds($deadline)));

            if ($seconds <= 0) {
                throw $this->client->failure(ConnectionFailure::Unreachable, $operation, $subscriber, title: 'Out of time');
            }
        }

        return $this->client->send($operation, $subscriber, static fn (PendingRequest $request): Response => $request->get($path, $query), $seconds);
    }

    /**
     * @return array<mixed>
     */
    private function body(Response $response, string $operation, SubscriberHash $subscriber): array
    {
        $this->client->assertSuccessful($response, $operation, $subscriber);
        $body = $response->json();

        if (! is_array($body)) {
            throw $this->client->failure(ConnectionFailure::RequestFailed, $operation, $subscriber, $response->status());
        }

        return $body;
    }

    private function memberPath(string $listId, SubscriberHash $subscriber): string
    {
        return '/lists/'.$listId.'/members/'.$subscriber->value();
    }

    private function text(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }

    private function instant(mixed $value): ?DateTimeImmutable
    {
        $text = $this->text($value);

        if ($text === null) {
            return null;
        }

        try {
            return new DateTimeImmutable($text);
        } catch (Exception) {
            return null;
        }
    }
}
