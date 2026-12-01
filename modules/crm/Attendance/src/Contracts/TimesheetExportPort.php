<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Contracts;

use FlexChassis\Wire\Signing\WireContext;

interface TimesheetExportPort
{
    public function render(WireContext $context, object $batch, object $lock): string;
}
