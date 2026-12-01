<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Contracts;

enum WakeupOutcome: string
{
    case Done = 'done';
    case Obsolete = 'obsolete';
    case Retry = 'retry';
    case DeadLetter = 'dead_letter';
}
