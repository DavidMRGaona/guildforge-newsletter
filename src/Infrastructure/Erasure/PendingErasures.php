<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Erasure;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Newsletter\Application\DTOs\PendingErasuresSummary;
use Modules\Newsletter\Application\DTOs\RegisteredErasure;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Enums\ErasureRegistration;
use Modules\Newsletter\Domain\Exceptions\NewsletterSettingsUnreadableException;
use Modules\Newsletter\Domain\ValueObjects\MailchimpApiKey;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\Infrastructure\Support\SubscriberFingerprint;
use RuntimeException;
use SensitiveParameter;

/**
 * The record of what the provider still has to delete for good. Written in the transaction that
 * erases the person's data, so it exists if and only if that one commits; what is written here
 * outlives a failing provider, a stopped queue or a restart.
 *
 * A row done stays a month, without the hash, so neither a sign-up that was waiting in the queue when
 * the erasure was asked for nor the box ticked on registering (RegistrationChoices) puts the person
 * back on the list. Sign-ups older than a week are dropped by themselves (SubscribeToNewsletterJob),
 * so the queue may stop for as long as it does.
 */
final readonly class PendingErasures
{
    public const int DAYS_KEPT_ONCE_DONE = 30;

    /** Hours without success from which somebody is told, when it might still pass by itself */
    public const int HOURS_BEFORE_OVERDUE = 24;

    /** Failures that will not pass by themselves */
    private const array NEEDS_SOMEBODY = [
        ConnectionFailure::InvalidApiKey,
        ConnectionFailure::ListNotFound,
        ConnectionFailure::NotConfigured,
        ConnectionFailure::UnreadableRecord,
    ];

    /** Times to write the row again when the cleaning takes it away in between */
    private const int REGISTER_TRIES = 3;

    public function __construct(
        private TimezoneServiceInterface $timezone,
        private NewsletterSettingsRepositoryInterface $settings,
    ) {}

    /**
     * In the caller's transaction. Asked for again, it changes nothing stored unless a sign-up was
     * asked for on the site since then: that one must be erased too.
     */
    public function register(string $listId, #[SensitiveParameter] SubscriberHash $subscriber): RegisteredErasure
    {
        $askedMs = Carbon::now()->getTimestampMs();
        $erasure = $this->writeDown($listId, $subscriber, $askedMs);

        return is_string($erasure)
            ? new RegisteredErasure($erasure, ErasureRegistration::Waiting, $askedMs)
            : new RegisteredErasure($erasure->id, $this->registerAgain($erasure, $subscriber, $askedMs), $askedMs);
    }

    /**
     * @return PendingErasureModel|string The id of the new one, or the one there was, locked and untouched
     */
    private function writeDown(string $listId, SubscriberHash $subscriber, int $askedMs): PendingErasureModel|string
    {
        for ($try = 0; $try < self::REGISTER_TRIES; $try++) {
            $signedBefore = $this->signedWithAKeyBefore($listId, $subscriber);

            if ($signedBefore instanceof PendingErasureModel) {
                return $signedBefore;
            }

            $id = (string) Str::uuid7();
            $written = PendingErasureModel::query()->insertOrIgnore([
                'id' => $id,
                'list_id' => $listId,
                'subscriber_hash' => Crypt::encryptString($subscriber->value()),
                'fingerprint' => SubscriberFingerprint::of($subscriber),
                'pending_since' => $this->stored(Carbon::createFromTimestampMs($askedMs)),
                'asked_ms' => $askedMs,
            ]);

            if ($written === 1) {
                return $id;
            }

            $erasure = $this->latestOf($listId, $subscriber);

            // Null when forgetDone() deleted it since: written again
            if ($erasure instanceof PendingErasureModel) {
                return $erasure;
            }
        }

        throw new RuntimeException('Newsletter: an erasure could not be written down');
    }

    /**
     * One written down before the application key changed carries another fingerprint, so the unique
     * index would let the same address in twice. Nothing is asked while the site keeps one key alone.
     */
    private function signedWithAKeyBefore(string $listId, SubscriberHash $subscriber): ?PendingErasureModel
    {
        return count(SubscriberFingerprint::everyOneOf($subscriber)) > 1 ? $this->latestOf($listId, $subscriber) : null;
    }

    /** Locked. There may be one for each key when the one before was missing for a while. */
    private function latestOf(string $listId, SubscriberHash $subscriber): ?PendingErasureModel
    {
        return $this->of($listId, $subscriber)->orderByDesc('asked_ms')->lockForUpdate()->first();
    }

    private function registerAgain(PendingErasureModel $erasure, SubscriberHash $subscriber, int $askedMs): ErasureRegistration
    {
        $signedUpSince = $erasure->signup_asked_ms !== null && $erasure->signup_asked_ms >= $erasure->asked_ms;

        if ($erasure->completed_at === null) {
            if ($signedUpSince) {
                $erasure->fill(['asked_ms' => $askedMs, 'signup_asked_ms' => null])->save();
            }

            return $signedUpSince ? ErasureRegistration::Waiting : ErasureRegistration::AlreadyWaiting;
        }

        if (! $signedUpSince) {
            return ErasureRegistration::AlreadyDone;
        }

        $this->open($erasure, $subscriber, $askedMs);

        return ErasureRegistration::Waiting;
    }

    /**
     * The person came back after being deleted, and asked for it again at that moment. Written down as
     * new when the cleaning took the one done away since. One asked for later still, or waiting
     * already, stays as it is.
     */
    public function reopen(string $listId, #[SensitiveParameter] SubscriberHash $subscriber, int $askedMs): string
    {
        return DB::transaction(function () use ($listId, $subscriber, $askedMs): string {
            $erasure = $this->writeDown($listId, $subscriber, $askedMs);

            if (is_string($erasure)) {
                return $erasure;
            }

            if ($erasure->completed_at !== null && $erasure->asked_ms < $askedMs) {
                $this->open($erasure, $subscriber, $askedMs);
            }

            return $erasure->id;
        });
    }

    private function open(PendingErasureModel $erasure, SubscriberHash $subscriber, int $askedMs): void
    {
        $erasure->fill([
            'subscriber_hash' => $subscriber->value(),
            'pending_since' => Carbon::createFromTimestampMs($askedMs),
            'asked_ms' => $askedMs,
            'signup_asked_ms' => null,
            'attempts' => 0,
            'last_attempt_at' => null,
            'last_failure' => null,
            'notified_at' => null,
            'completed_at' => null,
        ])->save();
    }

    /**
     * A sign-up asked for on the site by somebody with an erasure: what tells, if they ask to be
     * erased again, that there is something new to erase. Somebody without one leaves no trace.
     */
    public function noteSignup(string $listId, #[SensitiveParameter] SubscriberHash $subscriber, int $askedMs): void
    {
        $this->of($listId, $subscriber)
            ->where('asked_ms', '<', $askedMs)
            ->where(static fn (Builder $query): Builder => $query->whereNull('signup_asked_ms')->orWhere('signup_asked_ms', '<', $askedMs))
            ->update(['signup_asked_ms' => $askedMs]);
    }

    /**
     * Whether the data of the address was erased at that moment or later, whatever the list was: the
     * chosen one may have changed since.
     */
    public function erasedSince(#[SensitiveParameter] SubscriberHash $subscriber, int $milliseconds): bool
    {
        return PendingErasureModel::query()
            ->whereIn('fingerprint', SubscriberFingerprint::everyOneOf($subscriber))
            ->where('asked_ms', '>=', $milliseconds)
            ->exists();
    }

    /**
     * Whether the address was deleted from the list, which then takes it back only through its own form.
     */
    public function deletedFrom(string $listId, #[SensitiveParameter] SubscriberHash $subscriber): bool
    {
        return $this->of($listId, $subscriber)->whereNotNull('completed_at')->exists();
    }

    /**
     * The erasure of the address on that list still waiting. One on another list (the one chosen
     * before) says nothing about a sign-up on this one.
     */
    public function waitingFor(string $listId, #[SensitiveParameter] SubscriberHash $subscriber): ?string
    {
        return $this->of($listId, $subscriber)->waiting()->first()?->id;
    }

    /**
     * Those only somebody can sort out (the key, the list, one that cannot be read), and those that
     * failed for a day.
     *
     * @return Collection<int, PendingErasureModel>
     */
    public function overdue(): Collection
    {
        return $this->overdueAmong(PendingErasureModel::query()->waiting()->orderBy('pending_since')->get());
    }

    /**
     * Why the last one tried among the overdue ones still waits.
     */
    public function overdueReason(): ?ConnectionFailure
    {
        $configured = $this->isConfigured();
        $latest = $this->overdue()->sortByDesc('last_attempt_at')->first();

        return $latest instanceof PendingErasureModel ? $this->failureOf($latest, $configured) : null;
    }

    public function summary(): PendingErasuresSummary
    {
        $waiting = PendingErasureModel::query()->waiting()->orderBy('pending_since')->get();
        $configured = $this->isConfigured();
        $latest = $waiting->filter($this->isReadable(...))->sortByDesc('last_attempt_at')
            ->first(fn (PendingErasureModel $erasure): bool => $this->failureOf($erasure, $configured) instanceof ConnectionFailure);

        return new PendingErasuresSummary(
            waiting: $waiting->count(),
            since: $waiting->first()?->pending_since,
            lastFailure: $latest?->last_failure,
        );
    }

    /**
     * @param  Collection<int, PendingErasureModel>  $waiting
     * @return Collection<int, PendingErasureModel>
     */
    private function overdueAmong(Collection $waiting): Collection
    {
        $configured = $this->isConfigured();
        $longAgo = Carbon::now()->subHours(self::HOURS_BEFORE_OVERDUE);

        return $waiting->filter(function (PendingErasureModel $erasure) use ($configured, $longAgo): bool {
            $failure = $this->failureOf($erasure, $configured);

            return $failure instanceof ConnectionFailure
                && (in_array($failure, self::NEEDS_SOMEBODY, true) || $erasure->pending_since <= $longAgo);
        })->values();
    }

    /**
     * Why it waits as things are now. What was written down may no longer hold: the application key before
     * is back, so it can be read again, and so can the key of the provider. Then nothing is known against
     * it until it is tried again, and the hourly command does it by itself.
     */
    private function failureOf(PendingErasureModel $erasure, bool $configured): ?ConnectionFailure
    {
        if (! $this->isReadable($erasure)) {
            return ConnectionFailure::UnreadableRecord;
        }

        return match ($erasure->last_failure) {
            ConnectionFailure::UnreadableRecord => null,
            ConnectionFailure::NotConfigured => $configured ? null : ConnectionFailure::NotConfigured,
            default => $erasure->last_failure,
        };
    }

    private function isConfigured(): bool
    {
        try {
            return $this->settings->current()->apiKey instanceof MailchimpApiKey;
        } catch (NewsletterSettingsUnreadableException) {
            return false;
        }
    }

    /**
     * Those that wait and nobody can say any more whose they are: the application key changed and the
     * site does not keep the one before. Trying again changes nothing.
     *
     * @return Collection<int, PendingErasureModel> The oldest first
     */
    public function unreadable(): Collection
    {
        return PendingErasureModel::query()->waiting()->orderBy('pending_since')->get()
            ->reject($this->isReadable(...))
            ->values();
    }

    /**
     * The overdue ones whose person is still known: the others are told and given up apart, since
     * whoever deletes those by hand says nothing about these.
     *
     * @return list<string>
     */
    public function overdueIds(): array
    {
        return $this->idsOf($this->overdue()->filter($this->isReadable(...)));
    }

    /**
     * @return list<string>
     */
    public function unreadableIds(): array
    {
        return $this->idsOf($this->unreadable());
    }

    /**
     * The administration says they are deleted. Only the ones it was shown, and only while they are
     * overdue: never one a passing failure would have sorted out, nor one that cannot be read.
     *
     * @param  list<string>  $ids
     * @return array<string, string> Why each one given up was still waiting, by id
     */
    public function giveUpOn(array $ids): array
    {
        return DB::transaction(fn (): array => $this->countAsDeleted(
            $this->overdueAmong(PendingErasureModel::query()->waiting()->whereKey($ids)->lockForUpdate()->get())->filter($this->isReadable(...)),
            static fn (PendingErasureModel $erasure): string => $erasure->last_failure->value ?? '',
        ));
    }

    /**
     * Somebody deleted them by hand. Only the ones it was shown, and only while they cannot be read: with
     * the key before back in place the site does it by itself.
     *
     * @param  list<string>  $ids
     * @return array<string, string> Why each one given up was still waiting, by id
     */
    public function giveUpOnUnreadable(array $ids): array
    {
        return DB::transaction(fn (): array => $this->countAsDeleted(
            PendingErasureModel::query()->waiting()->whereKey($ids)->lockForUpdate()->get()->reject($this->isReadable(...)),
            static fn (): string => ConnectionFailure::UnreadableRecord->value,
        ));
    }

    /**
     * @param  Collection<int, PendingErasureModel>  $erasures
     * @param  Closure(PendingErasureModel): string  $reason
     * @return array<string, string>
     */
    private function countAsDeleted(Collection $erasures, Closure $reason): array
    {
        $reasons = [];

        foreach ($erasures as $erasure) {
            $reasons[$erasure->id] = $reason($erasure);
            $erasure->fill(['subscriber_hash' => null, 'completed_at' => Carbon::now()])->save();
        }

        return $reasons;
    }

    private function isReadable(PendingErasureModel $erasure): bool
    {
        return $erasure->subscriber() instanceof SubscriberHash;
    }

    /**
     * @param  Collection<int, PendingErasureModel>  $erasures
     * @return list<string>
     */
    private function idsOf(Collection $erasures): array
    {
        return array_values($erasures->map(static fn (PendingErasureModel $erasure): string => $erasure->id)->all());
    }

    public function forgetDone(): void
    {
        PendingErasureModel::query()
            ->where('completed_at', '<', $this->stored(Carbon::now()->subDays(self::DAYS_KEPT_ONCE_DONE)))
            ->delete();
    }

    /**
     * @return Builder<PendingErasureModel>
     */
    private function of(string $listId, SubscriberHash $subscriber): Builder
    {
        return PendingErasureModel::query()
            ->where('list_id', $listId)
            ->whereIn('fingerprint', SubscriberFingerprint::everyOneOf($subscriber));
    }

    private function stored(Carbon $moment): string
    {
        return $this->timezone->toStorage($moment)->format('Y-m-d H:i:s');
    }
}
