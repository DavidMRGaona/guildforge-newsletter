<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Registration;

use App\Domain\Events\RegistrationFieldsSubmitted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Remembers that the account ticked «Quiero recibir el boletín», until its address is verified
 * (RegistrationSubscriber). Queued and after the commit, as the registration contract asks
 * (core#699). Whether the newsletter is still available is asked again: it may have stopped being
 * so while the listener waited.
 */
final class SubscribeAfterRegistration implements ShouldQueue
{
    use TriesAgainLater;

    public bool $afterCommit = true;

    public function __construct(
        private readonly RegistrationSubscriber $subscriber,
    ) {}

    public function handle(RegistrationFieldsSubmitted $event): void
    {
        if ($event->ticked(SubscribeOnRegistrationField::KEY)) {
            $this->subscriber->rememberChoice($event->userId);
        }
    }
}
