<?php

declare(strict_types=1);

namespace Modules\Newsletter\Infrastructure\Support;

use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * The name an account joins the list with: its public name, or none. The account name is only for
 * the team and never reaches the provider (#49), and a text such as «no public name» would end up in
 * the greeting of every newsletter.
 */
final class AccountSubscriberName
{
    public static function of(UserModel $account): ?string
    {
        $publicName = $account->display_name;

        return $publicName === null || PublicName::isMissing($publicName) ? null : trim($publicName);
    }
}
