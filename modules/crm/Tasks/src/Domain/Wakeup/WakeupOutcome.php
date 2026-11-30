<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Wakeup;

enum WakeupOutcome: string
{
    case Done = 'done';
    case Obsolete = 'obsolete';
    case Retry = 'retry';
    case DeadLetter = 'dead_letter';
}
