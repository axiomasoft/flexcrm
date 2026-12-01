<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Contracts;

use Illuminate\Database\Connection;

interface AttendanceQueryPort
{
    public function schedule(Connection $db, string $company, string $user, string $date): object;

    public function holidays(Connection $db, string $company, string $from, string $until): array;

    public function timesheet(Connection $db, string $company, string $month, ?string $user = null): array;
}
