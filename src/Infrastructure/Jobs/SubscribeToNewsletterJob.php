<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\Newsletter\Application\Services\ConnectionHealthInterface;
use Modules\Newsletter\Application\Services\NewsletterProviderInterface;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Application\Services\SubscribeFailureCounterInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Enums\SubscribeOutcome;
use Modules\Newsletter\Domain\Exceptions\NewsletterProviderException;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureProcessor;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Support\SubscriberFingerprint;
use Modules\Newsletter\Infrastructure\Support\SubscriberLock;
use SensitiveParameter;
use Throwable;

/**
 * Asks the provider to add an address to the list (double opt-in), outside the request.
 *
 * The payload is encrypted (the queue is the database, and failed jobs keep their payload) and
 * carries only the address and the name: the provider, with its key, is resolved in handle(), so
 * the key is never serialized. A failure the retries cannot fix (key refused, list gone, nothing
 * configured) gives up at once; the rest is tried again with waits. Giving up happens inside
 * handle(), which logs only the subscriber's fingerprint, counts the failure and returns, so the worker
 * never sees a failed job and never writes it to failed_jobs. failed() stays as a safety net for
 * what handle() cannot catch (a timeout, a worker killed mid-job): it does the same and removes the
 * copy the worker writes.
 */
final class SubscribeToNewsletterJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use ForgetsFailedJobCopy;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 4;

    /** Never longer than PendingErasures::DAYS_KEPT_ONCE_DONE */
    private const int DAYS_IT_MAY_WAIT = 7;

    /** Failures that trying again would not fix */
    private const array PERMANENT = [
        ConnectionFailure::InvalidApiKey,
        ConnectionFailure::ListNotFound,
        ConnectionFailure::NotConfigured,
        ConnectionFailure::UnreadableRecord,
        ConnectionFailure::Impersonation,
    ];

    /** Milliseconds since the epoch when it was asked for; not there in a job queued before this was kept */
    public readonly ?int $requestedAt;

    public function __construct(
        #[SensitiveParameter] public readonly string $email,
        #[SensitiveParameter] public readonly ?string $name = null,
    ) {
        $this->requestedAt = Carbon::now()->getTimestampMs();
    }

    /**
     * @return list<int> Seconds to wait before each retry
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(NewsletterProviderInterface $provider, SubscribeFailureCounterInterface $failures, ?ConnectionHealthInterface $health = null): void
    {
        // The container passes it; a direct call may leave it out
        $health ??= app(ConnectionHealthInterface::class);

        try {
            // An erasure of the same person never crosses with it (SubscriberLock)
            $outcome = SubscriberLock::hold(
                SubscriberFingerprint::of(SubscriberHash::fromEmail($this->email)),
                fn (): ?SubscribeOutcome => $this->mayStillJoin() ? $provider->subscribe($this->email, $this->name) : null,
            );
        } catch (Throwable $e) {
            $permanent = $e instanceof NewsletterProviderException && in_array($e->failure, self::PERMANENT, true);

            if (! $permanent && $this->attempts() < $this->tries) {
                // The worker tries again after the next wait
                throw $e;
            }

            $this->giveUp($e, $failures, $health);

            return;
        }

        match ($outcome) {
            // The only answer that writes to the list: the provider is working
            SubscribeOutcome::ConfirmationRequested => $this->working($failures, $health),
            // The provider refused the address itself: an answer, not a reason to try again
            SubscribeOutcome::Rejected => $this->refused($failures, $health),
            // Nothing was written (already on the list, bounced, deleted for good) or asked (null):
            // says nothing about the provider
            SubscribeOutcome::AlreadyActive, SubscribeOutcome::NotReactivable, SubscribeOutcome::DeletedForGood, null => null,
        };
    }

    /**
     * Not when the person's data was erased after they asked to join: it would put them back on the
     * list. Nor when it waited for too long, well before the erasures done are forgotten: nothing
     * would say whether there was one. Asked for after an erasure still waiting, that one goes first, or it
     * would delete the new subscription later.
     *
     * @throws NewsletterProviderException when the erasure cannot be done yet
     */
    private function mayStillJoin(): bool
    {
        $erasures = app(PendingErasures::class);
        $subscriber = SubscriberHash::fromEmail($this->email);
        $askedMs = $this->requestedAt ?? null;

        if ($askedMs !== null && $askedMs <= Carbon::now()->subDays(self::DAYS_IT_MAY_WAIT)->getTimestampMs()) {
            Log::warning('Newsletter: a subscription waited in the queue for too long and was dropped', [
                'subscriber' => SubscriberFingerprint::forLog($subscriber),
            ]);

            return false;
        }

        // One queued by a version that did not keep it counts as older than any erasure
        if ($erasures->erasedSince($subscriber, $askedMs ?? 0)) {
            return false;
        }

        $listId = $this->listId();

        if ($listId === null) {
            return true;
        }

        $waiting = $erasures->waitingFor($listId, $subscriber);
        $failure = $waiting === null ? null : app(PendingErasureProcessor::class)->finishHeld($waiting);

        if ($failure instanceof ConnectionFailure) {
            throw NewsletterProviderException::because($failure, 'erase before subscribing');
        }

        // Noted when it was asked for, unless the erasure was not committed yet by then
        $erasures->noteSignup($listId, $subscriber, $askedMs ?? 0);

        return true;
    }

    /**
     * The provider refused the address. When it is one the site had deleted, that is why: neither a
     * failure of the provider nor a field missing in the form.
     */
    private function refused(SubscribeFailureCounterInterface $failures, ConnectionHealthInterface $health): void
    {
        $listId = $this->listId();

        if ($listId !== null && app(PendingErasures::class)->deletedFrom($listId, SubscriberHash::fromEmail($this->email))) {
            return;
        }

        $health->checkAfterFailures($failures->recordFailure());
    }

    private function listId(): ?string
    {
        return app(NewsletterSettingsRepositoryInterface::class)->get()->listId;
    }

    private function working(SubscribeFailureCounterInterface $failures, ConnectionHealthInterface $health): void
    {
        $failures->reset();
        // A new streak of refused sign-ups may be told about again
        $health->subscriptionsWorking();
    }

    /**
     * Safety net: the worker calls it only for what handle() could not catch (a timeout, too many
     * attempts after a worker was killed).
     */
    public function failed(?Throwable $exception): void
    {
        $this->giveUp($exception, app(SubscribeFailureCounterInterface::class), app(ConnectionHealthInterface::class));
        $this->forgetFailedCopy();
    }

    /**
     * The subscription will not be tried again: log the fingerprint (never the message: an exception may
     * carry the address) and count the failure, unless nothing left the site. Failures in a row ask for a connection check.
     */
    private function giveUp(?Throwable $exception, SubscribeFailureCounterInterface $failures, ConnectionHealthInterface $health): void
    {
        $failure = $exception instanceof NewsletterProviderException ? $exception->failure : null;

        Log::warning('Newsletter: a subscription could not be sent to the provider', [
            'subscriber' => SubscriberFingerprint::forLog(SubscriberHash::fromEmail($this->email)),
            'failure' => $failure->value ?? ($exception instanceof Throwable ? $exception::class : 'unknown'),
        ]);

        if ($failure !== ConnectionFailure::Impersonation) {
            // From the third in a row this only asks for a connection check (limited in frequency)
            $health->checkAfterFailures($failures->recordFailure());
        }
    }
}
