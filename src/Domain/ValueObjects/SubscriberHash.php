<?php

declare(strict_types=1);

namespace Modules\Newsletter\Domain\ValueObjects;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * How Mailchimp names a member: the MD5 of the lowercase address. Whoever has a list of addresses
 * can recognise one by it, so it is never logged nor stored in clear (SubscriberFingerprint is).
 */
final readonly class SubscriberHash
{
    private function __construct(
        private string $value,
    ) {}

    public static function fromEmail(#[SensitiveParameter] string $email): self
    {
        return new self(md5(mb_strtolower(trim($email))));
    }

    /** One kept (encrypted) by a pending erasure */
    public static function fromStored(#[SensitiveParameter] string $value): self
    {
        if (preg_match('/^[0-9a-f]{32}$/', $value) !== 1) {
            throw new InvalidArgumentException('Not a subscriber hash');
        }

        return new self($value);
    }

    public function value(): string
    {
        return $this->value;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => '********'];
    }
}
