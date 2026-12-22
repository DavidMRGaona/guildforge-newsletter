<?php

declare(strict_types=1);

namespace Modules\Newsletter\Domain\Exceptions;

use Modules\Newsletter\Domain\Enums\ConnectionFailure;
use RuntimeException;

/**
 * The provider could not do what was asked. The message never carries an address or a key: it
 * names the operation and the HTTP status at most. There is never a previous exception: the one of
 * the HTTP client names the URL, which holds the hash of the address, and a retried job logs both.
 */
final class NewsletterProviderException extends RuntimeException
{
    private function __construct(
        public readonly ConnectionFailure $failure,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(ConnectionFailure $failure, string $operation, ?int $status = null): self
    {
        $detail = $status === null ? '' : " (HTTP {$status})";

        return new self($failure, "Newsletter provider: {$operation} failed: {$failure->value}{$detail}");
    }
}
