<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureProcessor;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasures;
use Modules\Newsletter\Infrastructure\Support\SubscriberFingerprint;
use SensitiveParameter;
use Throwable;

/**
 * Somebody deleted from the provider less than 30 days ago asks to be erased again. Erasing twice must
 * change nothing stored, so nothing is written down: this asks the provider whether they came back
 * through its own form, and only then opens the erasure again, or writes it down anew when the
 * cleaning took it away meanwhile.
 *
 * Accepted: if this job is lost (the queue emptied by hand), nobody asks, and nothing on the site knows
 * they came back. While the provider does not answer it is not lost: the last try opens the erasure
 * again, and the hourly command finds out.
 *
 * Encrypted: it carries the hash the provider needs, never the address.
 */
final class CheckErasedSubscriberJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use ForgetsFailedJobCopy;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 4;

    public function __construct(
        public readonly string $listId,
        #[SensitiveParameter] public readonly string $subscriberHash,
        public readonly int $askedMs,
    ) {}

    /**
     * @return list<int> Seconds to wait before each retry
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(PendingErasureProcessor $processor, PendingErasures $erasures): void
    {
        $subscriber = SubscriberHash::fromStored($this->subscriberHash);
        $failure = $processor->checkAgain($this->listId, $subscriber, $this->askedMs);

        if (! $failure instanceof ConnectionFailure || $failure === ConnectionFailure::Impersonation) {
            return;
        }

        if ($this->attempts() < $this->tries) {
            $this->release($this->backoff()[$this->attempts() - 1] ?? 600);

            return;
        }

        $erasures->reopen($this->listId, $subscriber, $this->askedMs);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Newsletter: it could not be checked whether an erased subscriber came back', [
            'subscriber' => SubscriberFingerprint::forLog(SubscriberHash::fromStored($this->subscriberHash)),
            'exception' => $exception instanceof Throwable ? $exception::class : null,
        ]);
        $this->forgetFailedCopy();
    }
}
