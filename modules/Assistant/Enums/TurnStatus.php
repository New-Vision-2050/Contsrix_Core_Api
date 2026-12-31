<?php

declare(strict_types=1);

namespace Modules\Assistant\Enums;

enum TurnStatus: string
{
    case RUNNING = 'running';
    case DONE = 'done';
    case FAILED = 'failed';
}
