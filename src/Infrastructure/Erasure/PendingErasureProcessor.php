<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Erasure;

use App\Application\Services\TimezoneServiceInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Newsletter\Application\Services\NewsletterProviderFactoryInterface;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\Exceptions\NewsletterProviderException;
use Modules\Newsletter\Domain\Exceptions\NewsletterSettingsUnreadableException;
use Modules\Newsletter\Domain\ValueObjects\MailchimpApiKey;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Persistence\Eloquent\Models\PendingErasureModel;
use Throwable;

/**
 * Asks the provider to delete what is waiting, with the key saved now and the list each erasure
 * was asked for. One is done only when the provider proves it; anything else stays waiting, with
 * the reason, for as long as it takes. Repeating one is harmless.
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

        $failure = $this->erase($erasure);

        // Not an attempt: nothing leaves the site then
        if ($failure === ConnectionFailure::Impersonation) {
            return $failure;
        }

        $now = $this->timezone->toStorage(Carbon::now());
        // Asked for again meanwhile: that one still has to be done
        $same = PendingErasureModel::query()->waiting()->whereKey($id)
            ->where('requested_at', $this->timezone->toStorage($erasure->requested_at));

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
        try {
            $apiKey = $this->settings->current()->apiKey;

            if (! $apiKey instanceof MailchimpApiKey) {
                return ConnectionFailure::NotConfigured;
            }

            $subscriber = SubscriberHash::fromStored((string) $erasure->subscriber_hash);
        } catch (NewsletterSettingsUnreadableException) {
            return ConnectionFailure::NotConfigured;
        } catch (DecryptException|InvalidArgumentException) {
            return ConnectionFailure::UnreadableRecord;
        }

        try {
            $this->factory->subscriberData($apiKey)->erase($erasure->list_id, $subscriber);
        } catch (NewsletterProviderException $exception) {
            return $exception->failure;
        } catch (Throwable $exception) {
            // The class only: a message may carry the address of the request
            Log::warning('Newsletter: deleting a subscriber failed unexpectedly', ['exception' => $exception::class]);

            return ConnectionFailure::RequestFailed;
        }

        return null;
    }
}
