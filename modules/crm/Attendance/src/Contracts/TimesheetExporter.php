<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Contracts;

use FlexCMS\Wire\Signing\WireContext;

interface TimesheetExporter
{
    public function render(WireContext $context, object $batch, object $lock): string;
}
