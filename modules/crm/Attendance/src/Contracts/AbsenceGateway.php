<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Contracts;

use Illuminate\Database\Connection;

interface AbsenceGateway
{
    public function request(Connection $db, string $company, string $user, array $input): string;

    public function approve(Connection $db, string $company, string $id): array;

    public function reject(Connection $db, string $company, string $id): void;
}
