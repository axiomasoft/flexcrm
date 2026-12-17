<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts;

use Illuminate\Database\Query\Builder;

interface PreparedDepartmentAdmission
{
    public function revalidate(): void;

    /** Restrict the owner query before applying limits, ordering and counts. */
    public function restrict(Builder $query, string $alias): void;

    public function assertRow(array $facts): void;

    #[\NoDiscard]
    public function project(array $record): array;
}
