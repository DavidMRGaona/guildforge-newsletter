<?php

declare(strict_types=1);

namespace Modules\Newsletter\Application\DTOs;

use Modules\Newsletter\Domain\Enums\ErasureRegistration;

final readonly class RegisteredErasure
{
    public function __construct(
        public string $id,
        public ErasureRegistration $registration,
        /** When it was asked for this time, in milliseconds since the epoch */
        public int $askedMs,
    ) {}
}
