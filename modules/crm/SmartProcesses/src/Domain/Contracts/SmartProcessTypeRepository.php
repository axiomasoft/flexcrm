<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Contracts;

/**
 * Persistence contract for `smart_process.process_types`, `smart_process.pipelines`, and `smart_process.stages`.
 *
 * Uses plain array payloads so this contract remains in the ModuleContracts Deptrac layer.
 *
 * @phpstan-type SmartProcessTypeRow array{
 *     id: string,
 *     company_id: string,
 *     slug: string,
 *     entity_type_key: string,
 *     title: string,
 *     schema_version: int,
 *     created_at: string,
 *     updated_at: string
 * }
 * @phpstan-type SmartProcessPipelineRow array{
 *     id: string,
 *     company_id: string,
 *     process_type_id: string,
 *     title: string,
 *     is_default: bool,
 *     sort_order: int
 * }
 * @phpstan-type SmartProcessStageRow array{
 *     id: string,
 *     company_id: string,
 *     process_type_id: string,
 *     pipeline_id: ?string,
 *     code: string,
 *     title: string,
 *     sort_order: int,
 *     is_terminal: bool,
 *     stage_gate_rules: array<string, mixed>
 * }
 */
interface SmartProcessTypeRepository
{
    /**
     * @return list<SmartProcessTypeRow>
     */
    public function listByCompany(string $companyId): array;

    /**
     * @return SmartProcessTypeRow|null
     */
    public function findBySlug(string $companyId, string $slug): ?array;

    /**
     * @return SmartProcessTypeRow|null
     */
    public function findById(string $companyId, string $id): ?array;

    /**
     * @param SmartProcessTypeRow $type
     * @return SmartProcessTypeRow
     */
    public function upsertType(array $type): array;

    /**
     * @return list<SmartProcessPipelineRow>
     */
    public function listPipelines(string $companyId, string $processTypeId): array;

    /**
     * @param SmartProcessPipelineRow $pipeline
     * @return SmartProcessPipelineRow
     */
    public function upsertPipeline(array $pipeline): array;

    /**
     * @return list<SmartProcessStageRow>
     */
    public function listStages(string $companyId, string $processTypeId, ?string $pipelineId = null): array;

    /**
     * @return SmartProcessStageRow|null
     */
    public function findStageById(string $companyId, string $stageId): ?array;

    /**
     * @param SmartProcessStageRow $stage
     * @return SmartProcessStageRow
     */
    public function upsertStage(array $stage): array;
}
