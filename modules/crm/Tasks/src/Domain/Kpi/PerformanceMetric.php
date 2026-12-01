<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Kpi;

enum PerformanceMetric: string
{
    case Assigned = 'assigned';
    case Submitted = 'submitted';
    case Completed = 'completed';
    case OnTime = 'on_time';
    case Overdue = 'overdue';
    case Rejected = 'rework_reject';
    case LoggedSeconds = 'logged_seconds';
}
