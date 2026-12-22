<?php

declare(strict_types=1);

namespace Modules\Newsletter\Domain\Enums;

/**
 * How the erasure of a subscriber ended in the provider. Anything else is a failure and is thrown.
 */
enum ErasureOutcome
{
    /** The list no longer has them */
    case Deleted;

    /** They signed up again after asking to be erased: that consent is newer, and nothing was deleted */
    case SignedUpAgain;
}
