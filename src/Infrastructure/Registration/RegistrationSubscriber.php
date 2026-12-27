<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Registration;

use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Newsletter\Application\Services\NewsletterAvailabilityInterface;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Application\Services\SubscriptionRequesterInterface;
use Modules\Newsletter\Domain\Enums\SubscriptionPlacement;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Analytics\NewsletterUsageEvents;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Support\AccountSubscriberName;

/**
 * Asks to join the list for an account that ticked the box on registering, once its address is
 * verified and only then (#39): an address nobody proved theirs would stay on the list with nobody
 * able to erase it.
 *
 * The address is read when the work runs and goes on to the encrypted subscription job. The choice
 * is taken only by an account that is verified, whatever comes of it: with the newsletter not
 * available, or the address erased since the box was ticked, it is dropped and nobody is signed up
 * later out of the blue. They can always ask from their account.
 *
 * Everything happens holding the account's row, taken first as an erasure takes it: whichever comes
 * second waits, so either the erasure finds the choice or this finds the account gone.
 */
final readonly class RegistrationSubscriber
{
    public function __construct(
        private RegistrationChoices $choices,
        private SubscriptionRequesterInterface $subscriptions,
        private NewsletterAvailabilityInterface $availability,
        private NewsletterSettingsRepositoryInterface $settings,
        private PendingErasures $erasures,
        private UsagePublisherInterface $usage,
    ) {}

    /**
     * Remembered even when the address is verified already, and taken at once: the verification may
     * be handled before or after this, and one of the two always finds the choice.
     */
    public function rememberChoice(string $userId): void
    {
        $this->record(DB::transaction(function () use ($userId): bool {
            $account = $this->hold($userId);

            if (! $account instanceof UserModel || ! $this->availability->isAvailable()) {
                return false;
            }

            // When they registered, not when the queue got here: an erasure asked for in between counts
            $askedMs = ($account->created_at ?? Carbon::now())->getTimestampMs();
            $this->choices->remember($userId, $askedMs);
            $this->noteForErasures($account, $askedMs);

            return $this->subscribe($account);
        }));
    }

    public function subscribeOnceVerified(string $userId): void
    {
        $this->record(DB::transaction(function () use ($userId): bool {
            $account = $this->hold($userId);

            return $account instanceof UserModel && $this->subscribe($account);
        }));
    }

    /**
     * The choice goes and the job is queued in the same transaction, or neither: a failure is tried
     * again.
     */
    private function subscribe(UserModel $account): bool
    {
        if ($account->email_verified_at === null) {
            return false;
        }

        $askedMs = $this->choices->take($account->id);

        if ($askedMs === null
            || ! $this->availability->isAvailable()
            || $this->erasures->erasedSince(SubscriberHash::fromEmail($account->email), $askedMs)) {
            return false;
        }

        $this->subscriptions->request($account->email, AccountSubscriberName::of($account));

        return true;
    }

    /**
     * An erasure of the address done before counts as asked for again only if somebody asked to
     * join since: without this, one asked for after ticking the box would go unnoticed.
     */
    private function noteForErasures(UserModel $account, int $askedMs): void
    {
        $listId = $this->settings->get()->listId;

        if ($listId !== null) {
            $this->erasures->noteSignup($listId, SubscriberHash::fromEmail($account->email), $askedMs);
        }
    }

    /**
     * The account, held until the transaction ends. Null when it is gone, deactivated or anonymized.
     * `FOR NO KEY UPDATE`, as the core holds it; SQLite has no row locks.
     */
    private function hold(string $userId): ?UserModel
    {
        $account = UserModel::query()->withTrashed()->whereKey($userId)->lock('for no key update')->first();

        return $account instanceof UserModel && $account->anonymized_at === null && $account->deleted_at === null
            ? $account
            : null;
    }

    private function record(bool $requested): void
    {
        if ($requested) {
            // Recorded as the system when a queue worker runs it; with the sync queue, as the visitor of the request
            $this->usage->record(NewsletterUsageEvents::REQUESTED, ['placement' => SubscriptionPlacement::Registration]);
        }
    }
}
