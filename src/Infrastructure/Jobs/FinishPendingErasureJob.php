<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureNotices;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureProcessor;

/**
 * Deletes a subscriber from the provider soon after their data was erased here. It carries only the
 * id of the erasure: nothing about the person is in the queue. When it gives up, or never runs, the
 * hourly `newsletter:finish-erasures` goes on.
 */
final class FinishPendingErasureJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 4;

    /** Failures that may pass in a few minutes */
    private const array MAY_PASS = [ConnectionFailure::Unreachable, ConnectionFailure::RequestFailed];

    public function __construct(
        public readonly string $erasureId,
    ) {}

    /**
     * @return list<int> Seconds to wait before each retry
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(PendingErasureProcessor $processor, PendingErasureNotices $notices): void
    {
        $failure = $processor->finish($this->erasureId);

        if (! $failure instanceof ConnectionFailure) {
            return;
        }

        if (in_array($failure, self::MAY_PASS, true) && $this->attempts() < $this->tries) {
            $this->release($this->backoff()[$this->attempts() - 1] ?? 600);

            return;
        }

        $notices->tellWhenDue();
    }
}
