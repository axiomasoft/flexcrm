<?php

declare(strict_types=1);

use FlexCrm\Modules\Audit\Presentation\Console\AuditMaintenanceCommands;
use Illuminate\Console\Scheduling\Schedule;

AuditMaintenanceCommands::register();
app()->afterResolving(Schedule::class, AuditMaintenanceCommands::schedule(...));
