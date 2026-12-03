<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

interface DuplicateVisibility
{
    /**
     * Filter matched candidate records to the subset readable by the current authorization scope.
     *
     * @param  list<array<string, mixed>>  $records
     * @param  array{
     *     account_id: string,
     *     company_id: string,
     *     actor_id: string,
     *     data_scope: string,
     *     department_plan: array<string, mixed>,
     *     company_scope_ids: list<string>,
     *     condition: array<string, mixed>,
     *     stage_scope: list<string>,
     *     mutation: bool,
     *     id_readable: bool
     * }  $scope
     * @return array<string, true>
     */
    public function visibleIds(RecordType $type, array $records, array $scope): array;
}
