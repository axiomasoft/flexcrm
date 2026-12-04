<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

/**
 * Pure role contract for `sales.pipelines` and `sales.stages` queries and lead mode lookup.
 *
 * @phpstan-type PipelineRecord array<string, mixed>
 * @phpstan-type StageRecord array<string, mixed>
 */
interface PipelineRepository
{
    /**
     * @return PipelineRecord|null
     */
    #[\NoDiscard]
    public function findPipelineById(string $companyId, string $pipelineId): ?array;

    /**
     * @return PipelineRecord|null
     */
    #[\NoDiscard]
    public function findDefaultPipeline(string $companyId): ?array;

    /**
     * @return StageRecord|null
     */
    #[\NoDiscard]
    public function findStageById(string $companyId, string $stageId): ?array;

    /**
     * @return StageRecord|null
     */
    #[\NoDiscard]
    public function findStageBySemantics(string $companyId, string $pipelineId, string $semantics): ?array;

    /**
     * @return list<array{pipeline: PipelineRecord, stages: list<StageRecord>}>
     */
    #[\NoDiscard]
    public function listPipelinesWithStages(string $companyId): array;

    /**
     * Resolves `sales.pipeline.lead_mode` (`disabled|optional|mandatory`) for the pipeline/company.
     */
    #[\NoDiscard]
    public function resolveLeadMode(string $companyId, ?string $pipelineId = null): string;
}
