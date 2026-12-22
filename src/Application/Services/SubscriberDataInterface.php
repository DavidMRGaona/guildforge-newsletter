<?php

declare(strict_types=1);

namespace Modules\Newsletter\Application\Services;

use Modules\Newsletter\Application\DTOs\SubscriberRecord;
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
     * @return bool False only when the list exists and has no such subscriber
     *
     * @throws NewsletterProviderException
     */
    public function isOnList(string $listId, #[SensitiveParameter] SubscriberHash $subscriber): bool;

    /**
     * Returns only once the list no longer has the subscriber, nor anything that identifies them. It
     * cannot be undone, and the provider then only lets the address back through its own form.
     *
     * @throws NewsletterProviderException
     */
    public function erase(string $listId, #[SensitiveParameter] SubscriberHash $subscriber): void;
}
