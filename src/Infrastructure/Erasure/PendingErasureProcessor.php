<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Erasure;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Newsletter\Application\DTOs\SubscriberStanding;
use Modules\Newsletter\Application\Services\NewsletterProviderFactoryInterface;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Application\Services\SubscriberDataInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Enums\ErasureOutcome;
use Modules\Newsletter\Domain\Exceptions\NewsletterProviderException;
use Modules\Newsletter\Domain\Exceptions\NewsletterSettingsUnreadableException;
use Modules\Newsletter\Domain\ValueObjects\MailchimpApiKey;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Modules\Newsletter\Infrastructure\Support\SubscriberFingerprint;
use Modules\Newsletter\Infrastructure\Support\SubscriberLock;
use SensitiveParameter;
use Throwable;

/**
 * Asks the provider to delete what is waiting, with the key saved now and the list each erasure
 * was asked for. One is done only when the provider proves it; anything else stays waiting, with
 * the reason, for as long as it takes. Repeating one is harmless, and only one worker is with an
 * address at a time.
 *
 * Whoever signs up again through the provider's own form while their erasure is stuck, and confirms
 * it, keeps the new subscription: that consent came later. The erasure is then over, with nothing
 * deleted, unless they asked to be erased once more after that (checkAgain()).
 */
final readonly class PendingErasureProcessor
{
    /** What would fail the same for every other erasure: the run stops there */
    private const array FAILS_FOR_ALL = [
        ConnectionFailure::Unreachable,
        ConnectionFailure::InvalidApiKey,
        ConnectionFailure::NotConfigured,
        ConnectionFailure::Impersonation,
    ];

    public function __construct(
        private PendingErasures $erasures,
        private NewsletterSettingsRepositoryInterface $settings,
        private NewsletterProviderFactoryInterface $factory,
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * @return ConnectionFailure|null Why it still waits; null when it is done or nobody waits for it
     */
    public function finish(string $id): ?ConnectionFailure
    {
        $fingerprint = PendingErasureModel::query()->waiting()->whereKey($id)->value('fingerprint');

        if (! is_string($fingerprint)) {
            return null;
        }

        try {
            return SubscriberLock::hold($fingerprint, fn (): ?ConnectionFailure => $this->finishHeld($id));
        } catch (LockTimeoutException) {
            // Somebody else is with this address: not an attempt, and it may be over in a moment
            return ConnectionFailure::RequestFailed;
        }
    }

    /**
     * The same, for whoever holds the address already (SubscriberLock).
     */
    public function finishHeld(string $id): ?ConnectionFailure
    {
        // Read again once held: another worker may have just finished it
        $erasure = PendingErasureModel::query()->waiting()->find($id);

        if (! $erasure instanceof PendingErasureModel) {
            return null;
        }

        $outcome = $this->erase($erasure);

        // Not an attempt: nothing leaves the site then
        if ($outcome === ConnectionFailure::Impersonation) {
            return $outcome;
        }

        $now = $this->timezone->toStorage(Carbon::now());
        // Asked for again meanwhile: that one still has to be done
        $same = PendingErasureModel::query()->waiting()->whereKey($id)->where('asked_ms', $erasure->asked_ms);

        if ($outcome instanceof ConnectionFailure) {
            $same->update(['attempts' => $erasure->attempts + 1, 'last_attempt_at' => $now, 'last_failure' => $outcome]);
            Log::warning('Newsletter: a subscriber could not be deleted from the provider; it is tried again', [
                'erasure_id' => $id,
                'failure' => $outcome->value,
                'attempts' => $erasure->attempts + 1,
            ]);

            return $outcome;
        }

        $same->update(['subscriber_hash' => null, 'completed_at' => $now, 'last_attempt_at' => $now, 'last_failure' => null]);
        Log::info($outcome === ErasureOutcome::SignedUpAgain
            ? 'Newsletter: a subscriber signed up again after asking to be deleted; the new subscription stays'
            : 'Newsletter: a subscriber was deleted from the provider', ['erasure_id' => $id]);

        return null;
    }

    /**
     * Somebody deleted already, or waiting to be, asks to be erased again and nothing here says they
     * came back: only the provider knows whether they did, through its own form. Written down only then.
     *
     * @return ConnectionFailure|null Why it could not be told; null once it is known (and erased)
     */
    public function checkAgain(string $id, string $listId, #[SensitiveParameter] SubscriberHash $subscriber, int $askedMs): ?ConnectionFailure
    {
        try {
            return SubscriberLock::hold(SubscriberFingerprint::of($subscriber), function () use ($id, $listId, $subscriber, $askedMs): ?ConnectionFailure {
                $standing = $this->standing($listId, $subscriber);

                if ($standing instanceof ConnectionFailure) {
                    return $standing;
                }

                // Not there, or back again after this one too
                if (! $standing instanceof SubscriberStanding || $standing->confirmedAfter($askedMs)) {
                    return null;
                }

                $waiting = PendingErasureModel::query()->waiting()->find($id);

                // The first one deletes them all the same
                if ($waiting instanceof PendingErasureModel && ! $standing->confirmedAfter($waiting->asked_ms)) {
                    return null;
                }

                if (! $this->erasures->askedAgain($id, $subscriber, $askedMs)) {
                    return null;
                }

                // Waiting again from here on, so a failure is not this one's to tell
                $this->finishHeld($id);

                return null;
            });
        } catch (LockTimeoutException) {
            return ConnectionFailure::RequestFailed;
        }
    }

    /**
     * Everything that waits, one after another, the least tried first.
     *
     * @return int How many still wait
     */
    public function finishAll(): int
    {
        $this->erasures->forgetDone();

        $waiting = PendingErasureModel::query()->waiting()->orderBy('attempts')->orderBy('pending_since')->pluck('id');

        foreach ($waiting as $id) {
            if (in_array($this->finish((string) $id), self::FAILS_FOR_ALL, true)) {
                break;
            }
        }

        return PendingErasureModel::query()->waiting()->count();
    }

    private function standing(string $listId, SubscriberHash $subscriber): SubscriberStanding|ConnectionFailure|null
    {
        return $this->ask(static fn (SubscriberDataInterface $data): ?SubscriberStanding => $data->standing($listId, $subscriber));
    }

    private function erase(PendingErasureModel $erasure): ErasureOutcome|ConnectionFailure
    {
        return $this->ask(static function (SubscriberDataInterface $data) use ($erasure): ErasureOutcome|ConnectionFailure {
            try {
                $subscriber = SubscriberHash::fromStored((string) $erasure->subscriber_hash);
            } catch (DecryptException|InvalidArgumentException) {
                return ConnectionFailure::UnreadableRecord;
            }

            return $data->erase($erasure->list_id, $subscriber, $erasure->asked_ms);
        });
    }

    /**
     * With the key saved now. Whatever goes wrong comes back as the failure it is.
     *
     * @template T
     *
     * @param  Closure(SubscriberDataInterface): T  $question
     * @return T|ConnectionFailure
     */
    private function ask(Closure $question): mixed
    {
        try {
            $apiKey = $this->settings->current()->apiKey;

            return $apiKey instanceof MailchimpApiKey
                ? $question($this->factory->subscriberData($apiKey))
                : ConnectionFailure::NotConfigured;
        } catch (NewsletterSettingsUnreadableException) {
            return ConnectionFailure::NotConfigured;
        } catch (NewsletterProviderException $exception) {
            return $exception->failure;
        } catch (Throwable $exception) {
            // The class only: a message may carry the address of the request
            Log::warning('Newsletter: asking the provider about an erasure failed unexpectedly', ['exception' => $exception::class]);

            return ConnectionFailure::RequestFailed;
        }
    }
}
