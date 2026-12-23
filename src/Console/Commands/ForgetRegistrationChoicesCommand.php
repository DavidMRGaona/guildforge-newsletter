<?php

declare(strict_types=1);

namespace Modules\Newsletter\Console\Commands;

use Illuminate\Console\Command;
use Modules\Newsletter\Infrastructure\Registration\RegistrationChoices;

/**
 * Every day: forgets who ticked the box on registering and never verified their address in time, or
 * verified it while the module could not hear of it.
 */
final class ForgetRegistrationChoicesCommand extends Command
{
    protected $signature = 'newsletter:forget-registration-choices';

    protected $description = 'Forget who asked for the newsletter on registering and did not verify their address in time';

    public function handle(RegistrationChoices $choices): int
    {
        $this->info("Forgotten: {$choices->forgetStale()}.");

        return self::SUCCESS;
    }
}
