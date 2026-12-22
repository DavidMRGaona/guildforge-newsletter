<?php

declare(strict_types=1);

namespace Modules\Newsletter\Console\Commands;

use Illuminate\Console\Command;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureNotices;
use Modules\Newsletter\Infrastructure\Erasure\PendingErasureProcessor;

/**
 * Every hour: deletes from the provider the subscribers whose data was erased here and that could
 * not be deleted then, tells whoever configures the newsletter when it is due, and forgets the ones
 * done. With nothing waiting it asks the provider nothing.
 */
final class FinishErasuresCommand extends Command
{
    protected $signature = 'newsletter:finish-erasures';

    protected $description = 'Delete from the provider the subscribers whose data was erased and are still there';

    public function handle(PendingErasureProcessor $processor, PendingErasureNotices $notices): int
    {
        $left = $processor->finishAll();
        $notices->tellWhenDue();

        if ($left > 0) {
            $this->warn("Still waiting: {$left}. They are tried again on the next run.");

            return self::FAILURE;
        }

        $this->info('Nothing is waiting.');

        return self::SUCCESS;
    }
}
