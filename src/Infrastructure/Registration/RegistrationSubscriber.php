<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Registration;

use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Domain\Entities\User;
use App\Domain\Repositories\UserRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use Illuminate\Support\Facades\DB;
use Modules\Newsletter\Application\Services\NewsletterAvailabilityInterface;
use Modules\Newsletter\Application\Services\SubscriptionRequesterInterface;
use Modules\Newsletter\Domain\Enums\SubscriptionPlacement;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Analytics\NewsletterUsageEvents;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;

/**
 * Asks to join the list for an account that ticked the box on registering, once its address is
 * verified and only then (#39): an address nobody proved theirs would stay on the list with nobody
 * able to erase it.
 *
 * The address is read when the work runs and goes on to the encrypted subscription job. The choice
 * is taken only by an account that is verified, whatever comes of it: with the newsletter not
 * available, or the address erased since the box was ticked, it is dropped and nobody is signed up
 * later out of the blue. They can always ask from their account.
 */
final readonly class RegistrationSubscriber
{
    public function __construct(
        private RegistrationChoices $choices,
        private SubscriptionRequesterInterface $subscriptions,
        private NewsletterAvailabilityInterface $availability,
        private PendingErasures $erasures,
        private UserRepositoryInterface $users,
        private UsagePublisherInterface $usage,
    ) {}

    /**
     * Remembered first and looked at afterwards, even when the address is verified already: the
     * verification may be handled at the same time, and one of the two always finds the choice.
     */
    public function rememberChoice(string $userId): void
    {
        if (! $this->availability->isAvailable() || ! $this->account($userId) instanceof User) {
            return;
        }

        $this->choices->remember($userId);
        $this->subscribeOnceVerified($userId);
    }

    public function subscribeOnceVerified(string $userId): void
    {
        $user = $this->account($userId);

        if (! $user instanceof User || ! $user->isEmailVerified()) {
            return;
        }

        // The choice goes and the job is queued together, or neither: a failure is tried again
        $requested = DB::transaction(function () use ($user, $userId): bool {
            $askedMs = $this->choices->take($userId);

            if ($askedMs === null
                || ! $this->availability->isAvailable()
                || $this->erasures->erasedSince(SubscriberHash::fromEmail($user->email()), $askedMs)) {
                return false;
            }

            $this->subscriptions->request($user->email(), $user->name());

            return true;
        });

        if ($requested) {
            // Recorded as the system when a queue worker runs it; with the sync queue, as the visitor of the request
            $this->usage->record(NewsletterUsageEvents::REQUESTED, ['placement' => SubscriptionPlacement::Registration]);
        }
    }

    private function account(string $userId): ?User
    {
        $user = $this->users->findById(new UserId($userId));

        return $user instanceof User && ! $user->isAnonymized() ? $user : null;
    }
}
