<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Erasure;

use App\Application\Services\TimezoneServiceInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Modules\Newsletter\Application\DTOs\PendingErasuresSummary;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\Infrastructure\Support\SubscriberFingerprint;
use SensitiveParameter;

/**
 * The record of what the provider still has to delete for good. Written in the transaction that
 * erases the person's data, so it exists if and only if that one commits; what is written here
 * outlives a failing provider, a stopped queue or a restart.
 *
 * A row done stays a day, without the hash, so a sign-up that was waiting in the queue when the
 * erasure was asked for does not put the person back on the list.
 */
final readonly class PendingErasures
{
    /** Far longer than the retries of a queued sign-up */
    public const int HOURS_KEPT_ONCE_DONE = 24;

    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * @return string The id of the erasure, new or the one that was already waiting
     */
    public function register(string $listId, #[SensitiveParameter] SubscriberHash $subscriber): string
    {
        $now = Carbon::now();
        $stored = $this->timezone->toStorage($now)->format('Y-m-d H:i:s');
        $fingerprint = SubscriberFingerprint::of($subscriber);

        PendingErasureModel::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'list_id' => $listId,
            'subscriber_hash' => Crypt::encryptString($subscriber->value()),
            'fingerprint' => $fingerprint,
            'pending_since' => $stored,
            'requested_at' => $stored,
        ]);

        $erasure = PendingErasureModel::query()
            ->where('list_id', $listId)
            ->where('fingerprint', $fingerprint)
            ->lockForUpdate()
            ->firstOrFail();

        if ($erasure->completed_at !== null) {
            $erasure->fill([
                'subscriber_hash' => $subscriber->value(),
                'pending_since' => $now,
                'attempts' => 0,
                'last_attempt_at' => null,
                'last_failure' => null,
                'notified_at' => null,
                'completed_at' => null,
            ]);
        }

        $erasure->fill(['requested_at' => $now])->save();

        return $erasure->id;
    }

    /**
     * Whether the data of the address was erased at that moment or later.
     *
     * @param  int  $timestamp  Seconds since the epoch
     */
    public function erasedSince(#[SensitiveParameter] SubscriberHash $subscriber, int $timestamp): bool
    {
        return PendingErasureModel::query()
            ->where('fingerprint', SubscriberFingerprint::of($subscriber))
            ->where('requested_at', '>=', $this->timezone->toStorage(Carbon::createFromTimestamp($timestamp)))
            ->exists();
    }

    /**
     * @return list<string> Ids of the erasures of the address still waiting
     */
    public function waitingFor(#[SensitiveParameter] SubscriberHash $subscriber): array
    {
        /** @var list<string> $ids */
        $ids = PendingErasureModel::query()->waiting()
            ->where('fingerprint', SubscriberFingerprint::of($subscriber))
            ->pluck('id')
            ->all();

        return $ids;
    }

    public function summary(): PendingErasuresSummary
    {
        $latest = PendingErasureModel::query()->waiting()->whereNotNull('last_failure')->orderByDesc('last_attempt_at')->first();

        return new PendingErasuresSummary(
            waiting: PendingErasureModel::query()->waiting()->count(),
            failed: PendingErasureModel::query()->waiting()->whereNotNull('last_failure')->count(),
            since: PendingErasureModel::query()->waiting()->orderBy('pending_since')->first()?->pending_since,
            lastFailure: $latest?->last_failure,
        );
    }

    /**
     * The administration says they are deleted: only those already tried without success, never one
     * nobody has tried yet.
     *
     * @return int How many
     */
    public function giveUpOnFailed(): int
    {
        return PendingErasureModel::query()->waiting()->whereNotNull('last_failure')->update([
            'subscriber_hash' => null,
            'completed_at' => $this->timezone->toStorage(Carbon::now()),
        ]);
    }

    public function forgetDone(): void
    {
        PendingErasureModel::query()
            ->where('completed_at', '<', $this->timezone->toStorage(Carbon::now()->subHours(self::HOURS_KEPT_ONCE_DONE)))
            ->delete();
    }
}
