<?php

declare(strict_types=1);

namespace Modules\Newsletter\Tests\Support;

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;

/**
 * What a new APP_KEY does to a site that is running, with the one before kept in APP_PREVIOUS_KEYS or not.
 */
trait ChangesApplicationKey
{
    protected function changeApplicationKey(bool $keepingTheOneBefore): void
    {
        $before = config('app.key');
        config([
            'app.key' => 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher'))),
            'app.previous_keys' => $keepingTheOneBefore ? [$before] : [],
        ]);
        $this->renewEncrypter();
    }

    /** Built with the keys of the configuration as they are now */
    protected function renewEncrypter(): void
    {
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }
}
