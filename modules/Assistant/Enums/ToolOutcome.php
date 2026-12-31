<?php

declare(strict_types=1);

namespace Modules\Assistant\Enums;

enum ToolOutcome: string
{
    case ALLOWED = 'allowed';
    case REFUSED = 'refused';
    case INVALID = 'invalid';
    case FAILED = 'failed';
}
