<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Erasure;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\Newsletter\Application\Services\NewsletterProviderFactoryInterface;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Application\Services\SubscriberDataInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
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
 * One waiting is always done, even when the person is back on the list through the provider's own
 * form: nothing proves it was them (the list may ask for no confirmation, and an import looks the
 * same), so it must not be a way to keep somebody else's data. They have to sign up once more.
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
        $erasure = PendingErasureModel::query()->waiting()->find($id);

        if (! $erasure instanceof PendingErasureModel) {
            return null;
        }

        $subscriber = $erasure->subscriber();

        try {
            // Signed with the key of now, as every sign-up is: the one written down may be older
            return SubscriberLock::hold($subscriber instanceof SubscriberHash ? SubscriberFingerprint::of($subscriber) : $erasure->fingerprint, fn (): ?ConnectionFailure => $this->finishHeld($id));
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

        $failure = $this->erase($erasure);

        // Not an attempt: nothing leaves the site then
        if ($failure === ConnectionFailure::Impersonation) {
            return $failure;
        }

        $now = $this->timezone->toStorage(Carbon::now());
        // Asked for again meanwhile: that one still has to be done
        $same = PendingErasureModel::query()->waiting()->whereKey($id)->where('asked_ms', $erasure->asked_ms);

        if ($failure instanceof ConnectionFailure) {
            $same->update(['attempts' => $erasure->attempts + 1, 'last_attempt_at' => $now, 'last_failure' => $failure]);
            Log::warning('Newsletter: a subscriber could not be deleted from the provider; it is tried again', [
                'erasure_id' => $id,
                'failure' => $failure->value,
                'attempts' => $erasure->attempts + 1,
            ]);

            return $failure;
        }

        $same->update(['subscriber_hash' => null, 'completed_at' => $now, 'last_attempt_at' => $now, 'last_failure' => null]);
        Log::info('Newsletter: a subscriber was deleted from the provider', ['erasure_id' => $id]);

        return null;
    }

    /**
     * Somebody deleted already asks to be erased again and nothing here says they came back: only the
     * provider knows whether they did, through its own form. Written down only then.
     *
     * @return ConnectionFailure|null Why it could not be told; null once it is known (and erased)
     */
    public function checkAgain(string $listId, #[SensitiveParameter] SubscriberHash $subscriber, int $askedMs): ?ConnectionFailure
    {
        try {
            return SubscriberLock::hold(SubscriberFingerprint::of($subscriber), function () use ($listId, $subscriber, $askedMs): ?ConnectionFailure {
                $back = $this->ask(static fn (SubscriberDataInterface $data): bool => $data->isOnList($listId, $subscriber));

                if ($back instanceof ConnectionFailure) {
                    return $back;
                }

                if ($back) {
                    // Waiting again from here on, so a failure is not this one's to tell
                    $this->finishHeld($this->erasures->reopen($listId, $subscriber, $askedMs));
                }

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

    private function erase(PendingErasureModel $erasure): ?ConnectionFailure
    {
        return $this->ask(static function (SubscriberDataInterface $data) use ($erasure): ?ConnectionFailure {
            $subscriber = $erasure->subscriber();

            if (! $subscriber instanceof SubscriberHash) {
                return ConnectionFailure::UnreadableRecord;
            }

            $data->erase($erasure->list_id, $subscriber);

            return null;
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
