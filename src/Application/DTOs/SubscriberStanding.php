<?php

declare(strict_types=1);

namespace Modules\Newsletter\Application\DTOs;

use DateTimeImmutable;

/**
 * Whether somebody is on the list and when they last confirmed they want to be.
 */
final readonly class SubscriberStanding
{
    /**
     * The provider's clock is not ours, and a confirmation may cross with the erasure: so close to it,
     * it is not a new consent.
     */
    public const int MARGIN_SECONDS = 120;

    private const string CONFIRMED = 'subscribed';

    public function __construct(
        public string $status,
        public ?DateTimeImmutable $confirmedAt,
    ) {}

    /**
     * Whether they signed up again once the erasure had been asked for (through the provider's own
     * form: the site finishes the erasure before any sign-up of its own). Only once confirmed: anybody
     * can write somebody else's address in that form, and that must not keep their data.
     */
    public function confirmedAfter(int $milliseconds): bool
    {
        return $this->status === self::CONFIRMED
            && $this->confirmedAt instanceof DateTimeImmutable
            && $this->confirmedAt->getTimestamp() > intdiv($milliseconds, 1000) + self::MARGIN_SECONDS;
    }
}
