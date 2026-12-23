<?php

declare(strict_types=1);

namespace Modules\Newsletter\Domain\Enums;

/**
 * What asking to erase a subscriber did to the record of what the provider still has to delete.
 */
enum ErasureRegistration
{
    /** Written down, or opened again: the provider has to be asked */
    case Waiting;

    /** It was already waiting and nothing changed: whoever was on it goes on */
    case AlreadyWaiting;

    /** Done less than 30 days ago, and nothing says here that they came back: nothing was written */
    case AlreadyDone;
}
