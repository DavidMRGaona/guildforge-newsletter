<?php

declare(strict_types=1);

namespace Modules\Newsletter\Domain\Enums;

/**
 * Where a subscription was asked for, only to count which surface is used (usage analytics).
 * The first four come from the web form; the browser says which, and anything else is `Other`.
 * `Profile` and `Registration` are set by the server alone: a browser never names them.
 */
enum SubscriptionPlacement: string
{
    case Footer = 'footer';
    case Popup = 'popup';
    case LinkPage = 'link_page';
    case Page = 'page';
    case Profile = 'profile';
    case Registration = 'registration';
    case Other = 'other';

    /**
     * What the web form may send, in the order the request validates it.
     *
     * @return list<string>
     */
    public static function sentByTheForm(): array
    {
        return [self::Footer->value, self::Popup->value, self::LinkPage->value, self::Page->value];
    }

    public static function fromForm(mixed $value): self
    {
        $placement = is_string($value) && in_array($value, self::sentByTheForm(), true) ? self::tryFrom($value) : null;

        return $placement ?? self::Other;
    }
}
