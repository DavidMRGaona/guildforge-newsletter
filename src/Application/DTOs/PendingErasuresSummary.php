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
        public ?DateTimeInterface $since,
        /** Of the ones whose person is still known: the panel tells the others apart */
        public ?ConnectionFailure $lastFailure,
    ) {}
}
