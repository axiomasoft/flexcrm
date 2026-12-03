<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Contracts;

/**
 * Persistence contract for `smart_process.records` (OCC versioned custom_fields JSONB records).
 *
 * @phpstan-type SmartProcessRecordRow array{
 *     id: string,
 *     company_id: string,
 *     process_type_id: string,
 *     pipeline_id: ?string,
 *     stage_id: ?string,
 *     owner_user_id: string,
 *     title: string,
 *     custom_fields: array<string, mixed>,
 *     version: int,
 *     created_at: string,
 *     updated_at: string
 * }
 */
interface SmartProcessRecordRepository
{
    /**
     * @return SmartProcessRecordRow|null
     */
    public function findById(string $companyId, string $processTypeId, string $recordId): ?array;

    /**
     * @param list<string> $recordIds
     * @return list<SmartProcessRecordRow>
     */
    public function findByIds(string $companyId, string $processTypeId, array $recordIds): array;

    /**
     * Lists records for a process type via the leakproof `idx_sp_records_company_type_stage`
     * B-tree index (zero JSONB casts), returning paginated rows and total count.
     *
     * @return array{rows: list<SmartProcessRecordRow>, total: int}
     */
    public function listByProcessType(string $companyId, string $processTypeId, int $limit, int $offset = 0): array;

    /**
     * @param SmartProcessRecordRow $record
     * @return SmartProcessRecordRow
     */
    public function insert(array $record): array;

    /**
     * Updates a record with optimistic concurrency control (`version = $expectedVersion`).
     * Returns null when the record does not exist or the version does not match.
     *
     * @param array{title?: string, owner_user_id?: string, custom_fields?: array<string, mixed>} $patch
     * @return SmartProcessRecordRow|null
     */
    public function update(string $companyId, string $recordId, int $expectedVersion, array $patch): ?array;

    /**
     * Moves a record to a new stage with optimistic concurrency control.
     *
     * @return SmartProcessRecordRow|null
     */
    public function updateStage(
        string $companyId,
        string $recordId,
        int $expectedVersion,
        string $stageId,
        ?string $pipelineId = null,
    ): ?array;

    public function delete(string $companyId, string $processTypeId, string $recordId): bool;
}
