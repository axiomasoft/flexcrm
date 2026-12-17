<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts;

interface DepartmentAdmission
{
    /** Resolve at Tx0. A null resource prepares a list read only. */
    #[\NoDiscard]
    public function prepare(
        AccessProof $operator,
        string $permission,
        array $fields,
        ?array $resource = null,
        ?array $input = null,
        array $query = [],
    ): PreparedDepartmentAdmission;
}
