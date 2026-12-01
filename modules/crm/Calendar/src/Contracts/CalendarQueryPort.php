<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Database\Connection;

interface CalendarQueryPort
{
    public function calendar(Connection $db, ScopeContext $scope, string $id, int $rank, bool $lock = false): object;

    public function calendars(Connection $db, ScopeContext $scope, int $rank): array;

    public function busy(Connection $db, ScopeContext $scope, array $calendars, DateTimeImmutable $from,
        DateTimeImmutable $until): array;
}
