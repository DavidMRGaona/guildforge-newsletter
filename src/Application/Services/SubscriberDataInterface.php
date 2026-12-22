<?php

declare(strict_types=1);

namespace Modules\Newsletter\Application\Services;

use Modules\Newsletter\Application\DTOs\SubscriberRecord;
use Modules\Newsletter\Application\DTOs\SubscriberStanding;
use Modules\Newsletter\Domain\Enums\ErasureOutcome;
use Modules\Newsletter\Domain\Exceptions\NewsletterProviderException;
use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use SensitiveParameter;

/**
 * What the provider keeps of a subscriber: handing it over and erasing it for good. By the hash of
 * the address, so a pending erasure never has to keep the address.
 *
 * Neither ever takes a missing list for a missing subscriber: an answer that does not prove it
 * fails with NewsletterProviderException.
 */
interface SubscriberDataInterface
{
    /**
     * @return SubscriberRecord|null Null only when the list exists and has no such subscriber
     *
     * @throws NewsletterProviderException
     */
    public function record(string $listId, #[SensitiveParameter] SubscriberHash $subscriber): ?SubscriberRecord;

    /**
     * @return SubscriberStanding|null Null only when the list exists and has no such subscriber
     *
     * @throws NewsletterProviderException
     */
    public function standing(string $listId, #[SensitiveParameter] SubscriberHash $subscriber): ?SubscriberStanding;

    /**
     * Returns only once the list no longer has the subscriber, nor anything that identifies them, or
     * when they signed up again after asking for it. It cannot be undone, and the provider then only
     * lets the address back through its own form.
     *
     * @param  int  $askedMs  When the erasure was asked for, in milliseconds since the epoch
     *
     * @throws NewsletterProviderException
     */
    public function erase(string $listId, #[SensitiveParameter] SubscriberHash $subscriber, int $askedMs): ErasureOutcome;
}
