<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Contracts;

/**
 * Persistence contract for `smart_process.blueprints` (`task_template` / `project_template`).
 *
 * @phpstan-type BlueprintRow array{
 *     id: string,
 *     company_id: string,
 *     blueprint_kind: string,
 *     title: string,
 *     spec: array<string, mixed>,
 *     created_at: string,
 *     updated_at: string
 * }
 */
interface BlueprintRepository
{
    /**
     * @return BlueprintRow|null
     */
    public function findById(string $companyId, string $blueprintId): ?array;

    /**
     * @return list<BlueprintRow>
     */
    public function listByKind(string $companyId, ?string $blueprintKind = null): array;

    /**
     * @param BlueprintRow $blueprint
     * @return BlueprintRow
     */
    public function insert(array $blueprint): array;
}
