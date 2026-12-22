<?php

declare(strict_types=1);

namespace Modules\Newsletter\Domain\Exceptions;

use RuntimeException;

/**
 * What is saved cannot be told: the settings cannot be read, or the key cannot be decrypted. Never
 * the same as «nothing is configured». Carries neither the value nor what failed.
 */
final class NewsletterSettingsUnreadableException extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self("The newsletter settings cannot be read: {$reason}");
    }
}
