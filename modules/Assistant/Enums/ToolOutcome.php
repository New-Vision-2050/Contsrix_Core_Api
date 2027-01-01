<?php

declare(strict_types=1);

namespace Modules\Assistant\Enums;

/** Kept in assistant_events. */
enum ToolOutcome: string
{
    case ALLOWED = 'allowed';
    case REFUSED = 'refused';
    case INVALID = 'invalid';
    case FAILED = 'failed';
    /** The user was asked for what is missing. */
    case ASKED = 'asked';
    case PROPOSED = 'proposed';
    case CONFIRMED = 'confirmed';
    case CANCELLED = 'cancelled';
}
