<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Registration;

use App\Domain\Events\UserEmailVerified;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The address of an account has just been verified: if it ticked the box on registering, now it
 * joins the list. Every other verification finds no choice and does nothing.
 */
final class SubscribeOnceVerified implements ShouldQueue
{
    use TriesAgainLater;

    public bool $afterCommit = true;

    public function __construct(
        private readonly RegistrationSubscriber $subscriber,
    ) {}

    public function handle(UserEmailVerified $event): void
    {
        $this->subscriber->subscribeOnceVerified($event->userId);
    }
}
