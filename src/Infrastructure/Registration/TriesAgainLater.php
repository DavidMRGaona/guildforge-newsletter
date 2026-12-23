<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Registration;

/**
 * The waits of the subscription job itself, for the listeners that lead to it: the database or the
 * account being busy passes by itself.
 */
trait TriesAgainLater
{
    public int $tries = 4;

    /**
     * @return list<int> Seconds to wait before each retry
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }
}
