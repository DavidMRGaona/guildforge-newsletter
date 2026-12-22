<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Services;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Modules\Newsletter\Application\Services\NewsletterSettingsRepositoryInterface;
use Modules\Newsletter\Application\Services\SubscriptionRequesterInterface;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Jobs\SubscribeToNewsletterJob;
use SensitiveParameter;

final readonly class QueuedSubscriptionRequester implements SubscriptionRequesterInterface
{
    public function __construct(
        private Dispatcher $bus,
        private ImpersonationContextInterface $impersonation,
        private NewsletterSettingsRepositoryInterface $settings,
        private PendingErasures $erasures,
    ) {}

    public function request(#[SensitiveParameter] string $email, #[SensitiveParameter] ?string $name): void
    {
        // The safety net neutralises the queue during an impersonation (core#569); do not rely on it
        if ($this->impersonation->isActive()) {
            return;
        }

        $job = new SubscribeToNewsletterJob($email, $name);
        $listId = $this->settings->get()->listId;

        // Before it is queued: if they ask to be erased meanwhile, the order of both is known
        if ($listId !== null && $job->requestedAt !== null) {
            $this->erasures->noteSignup($listId, SubscriberHash::fromEmail($email), $job->requestedAt);
        }

        $this->bus->dispatch($job);
    }
}
