<?php

declare(strict_types=1);

namespace Modules\Newsletter\Application\DTOs;

use DateTimeInterface;
use Modules\Newsletter\Domain\Enums\ConnectionFailure;

/**
 * How many subscribers the provider still has to delete, for the panel and the notices: never whose.
 */
final readonly class PendingErasuresSummary
{
    public function __construct(
        public int $waiting,
        /** Of those, the ones already tried without success */
        public int $failed,
        public ?DateTimeInterface $since,
        public ?ConnectionFailure $lastFailure,
    ) {}
}
