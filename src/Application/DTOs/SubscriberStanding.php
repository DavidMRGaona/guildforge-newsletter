<?php

declare(strict_types=1);

namespace Modules\Newsletter\Application\DTOs;

use DateTimeImmutable;

/**
 * Whether somebody is on the list and since when they last asked to be.
 */
final readonly class SubscriberStanding
{
    /**
     * A sign-up of the site already on its way when the erasure was asked for lands a few seconds
     * after it, and the provider's clock is not ours: neither is a new consent.
     */
    public const int MARGIN_SECONDS = 120;

    /** Statuses of somebody who wants the newsletter */
    private const array WANTS_IT = ['subscribed', 'pending'];

    public function __construct(
        public string $status,
        public ?DateTimeImmutable $signedUpAt,
    ) {}

    /**
     * Whether they signed up again once the erasure had been asked for (through the provider's own
     * form: the site finishes the erasure before any sign-up of its own).
     */
    public function signedUpAfter(int $milliseconds): bool
    {
        return in_array($this->status, self::WANTS_IT, true)
            && $this->signedUpAt instanceof DateTimeImmutable
            && $this->signedUpAt->getTimestamp() > intdiv($milliseconds, 1000) + self::MARGIN_SECONDS;
    }
}
