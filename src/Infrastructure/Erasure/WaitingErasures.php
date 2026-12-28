<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Erasure;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;

/**
 * The erasures that wait, as they are at one moment (PendingErasures::waiting()): each one is read and
 * decrypted once, and the settings at most once. Whoever asks keeps it for as long as that moment
 * lasts, a page or a run, and asks for another one after changing anything.
 */
final class WaitingErasures
{
    /** Failures that will not pass by themselves */
    private const array NEEDS_SOMEBODY = [
        ConnectionFailure::InvalidApiKey,
        ConnectionFailure::ListNotFound,
        ConnectionFailure::NotConfigured,
    ];

    /** @var Collection<int, PendingErasureModel> The oldest first */
    public readonly Collection $readable;

    /**
     * Nobody can say any more whose they are: the application key changed and the site does not keep
     * the one before. Trying again changes nothing, tried already or not.
     *
     * @var Collection<int, PendingErasureModel> The oldest first
     */
    public readonly Collection $unreadable;

    /**
     * The ones whose person is still known and that only somebody can sort out (the key, the list), or
     * that failed for a day. The unreadable ones are told and given up apart: whoever deletes those by
     * hand says nothing about these.
     *
     * @var Collection<int, PendingErasureModel>
     */
    public readonly Collection $overdue;

    private ?bool $configured = null;

    /**
     * @param  Collection<int, PendingErasureModel>  $all  The oldest first
     * @param  Closure(): bool  $isConfigured  Whether there is a key of the provider that can be read
     */
    public function __construct(
        public readonly Collection $all,
        private readonly Closure $isConfigured,
    ) {
        $readable = $unreadable = [];

        foreach ($all as $erasure) {
            if ($erasure->subscriber() instanceof SubscriberHash) {
                $readable[] = $erasure;
            } else {
                $unreadable[] = $erasure;
            }
        }

        $this->readable = new Collection($readable);
        $this->unreadable = new Collection($unreadable);

        $longAgo = Carbon::now()->subHours(PendingErasures::HOURS_BEFORE_OVERDUE);
        $this->overdue = $this->readable->filter(function (PendingErasureModel $erasure) use ($longAgo): bool {
            $failure = $this->failureOf($erasure);

            return $failure instanceof ConnectionFailure
                && (in_array($failure, self::NEEDS_SOMEBODY, true) || $erasure->pending_since <= $longAgo);
        })->values();
    }

    /**
     * Why the last one tried still waits, among the ones whose person is known: what happens to the
     * others is told apart.
     */
    public function lastFailure(): ?ConnectionFailure
    {
        return $this->readable->sortByDesc('last_attempt_at')
            ->first(fn (PendingErasureModel $erasure): bool => $this->failureOf($erasure) instanceof ConnectionFailure)
            ?->last_failure;
    }

    /**
     * What somebody has to be told, or null when nobody is needed. One that cannot be read may wait for
     * good, so it never hides what does have a remedy: it is the reason only when there is no other.
     */
    public function reasonToTell(): ?ConnectionFailure
    {
        return $this->overdue->sortByDesc('last_attempt_at')->first()->last_failure
            ?? ($this->unreadable->isEmpty() ? null : ConnectionFailure::UnreadableRecord);
    }

    /**
     * Why it waits as things are now. What was written down may no longer hold: the application key before
     * is back, so it can be read again, and so can the key of the provider. Then nothing is known against
     * it until it is tried again, and the hourly command does it by itself.
     */
    private function failureOf(PendingErasureModel $erasure): ?ConnectionFailure
    {
        return match ($erasure->last_failure) {
            ConnectionFailure::UnreadableRecord => null,
            ConnectionFailure::NotConfigured => $this->isConfigured() ? null : ConnectionFailure::NotConfigured,
            default => $erasure->last_failure,
        };
    }

    private function isConfigured(): bool
    {
        return $this->configured ??= ($this->isConfigured)();
    }
}
