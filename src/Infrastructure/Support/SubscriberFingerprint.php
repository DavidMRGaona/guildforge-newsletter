<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Support;

use Modules\Newsletter\Domain\ValueObjects\SubscriberHash;
use SensitiveParameter;

/**
 * An address as the site may write it down: the subscriber hash signed with the application key.
 * The hash alone (a plain MD5) lets whoever has a list of addresses recognise one; this does not,
 * and still tells two lines of the log about the same address apart from the rest.
 */
final class SubscriberFingerprint
{
    private const int LOG_LENGTH = 16;

    public static function of(#[SensitiveParameter] SubscriberHash $hash): string
    {
        return self::signedWith((string) config('app.key'), $hash);
    }

    /**
     * To look for what was written down before the application key changed: the one of now first, then
     * those of the keys the site still keeps (APP_PREVIOUS_KEYS).
     *
     * @return non-empty-list<string>
     */
    public static function everyOneOf(#[SensitiveParameter] SubscriberHash $hash): array
    {
        $previous = array_filter((array) config('app.previous_keys', []), static fn (mixed $key): bool => is_string($key) && $key !== '');

        return [self::of($hash), ...array_map(static fn (string $key): string => self::signedWith($key, $hash), array_values($previous))];
    }

    /** Short, for a log line */
    public static function forLog(#[SensitiveParameter] SubscriberHash $hash): string
    {
        return substr(self::of($hash), 0, self::LOG_LENGTH);
    }

    private static function signedWith(#[SensitiveParameter] string $key, #[SensitiveParameter] SubscriberHash $hash): string
    {
        return hash_hmac('sha256', 'newsletter-subscriber|'.$hash->value(), $key);
    }
}
