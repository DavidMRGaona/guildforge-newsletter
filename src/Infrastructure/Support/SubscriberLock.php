<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Support;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * One thing at a time with each address in the provider: a sign-up on its way and an erasure of the
 * same person would otherwise cross, and the sign-up could land once the erasure is done. Shared by
 * every worker, by the fingerprint of the address.
 */
final class SubscriberLock
{
    /** Longer than every request made while holding it (a sign-up that finishes an erasure first) */
    private const int HELD_SECONDS = 90;

    private const int WAIT_SECONDS = 30;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws LockTimeoutException when somebody else keeps it: nothing was done
     */
    public static function hold(string $fingerprint, Closure $callback): mixed
    {
        return Cache::lock('newsletter:subscriber:'.$fingerprint, self::HELD_SECONDS)->block(self::WAIT_SECONDS, $callback);
    }
}
