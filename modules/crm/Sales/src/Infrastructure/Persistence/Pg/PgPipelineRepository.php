<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg;

use Closure;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use FlexCrm\Modules\Sales\Domain\Enums\LeadMode;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `sales.pipelines` and `sales.stages`.
 */
final readonly class PgPipelineRepository implements PipelineRepository
{
    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     */
    public function __construct(ConnectionInterface|Closure $connection)
    {
        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    public function findPipelineById(string $companyId, string $pipelineId): ?array
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM sales.pipelines WHERE company_id = ? AND id = ?',
            [$companyId, $pipelineId],
            false,
        );

        return $row !== null ? (array) $row : null;
    }

    public function findDefaultPipeline(string $companyId): ?array
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM sales.pipelines WHERE company_id = ? ORDER BY id ASC LIMIT 1',
            [$companyId],
            false,
        );

        return $row !== null ? (array) $row : null;
    }

    public function findStageById(string $companyId, string $stageId): ?array
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM sales.stages WHERE company_id = ? AND id = ?',
            [$companyId, $stageId],
            false,
        );

        return $row !== null ? (array) $row : null;
    }

    public function findStageBySemantics(string $companyId, string $pipelineId, string $semantics): ?array
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM sales.stages WHERE company_id = ? AND pipeline_id = ? AND semantics = ? ORDER BY sort_order ASC LIMIT 1',
            [$companyId, $pipelineId, $semantics],
            false,
        );

        return $row !== null ? (array) $row : null;
    }

    public function listPipelinesWithStages(string $companyId): array
    {
        $db = ($this->connection)();
        $pipelines = $db->select(
            'SELECT * FROM sales.pipelines WHERE company_id = ? ORDER BY id ASC',
            [$companyId],
            false,
        );
        $stages = $db->select(
            'SELECT * FROM sales.stages WHERE company_id = ? ORDER BY sort_order ASC, id ASC',
            [$companyId],
            false,
        );

        /** @var array<string, list<array<string, mixed>>> $stagesByPipeline */
        $stagesByPipeline = [];
        foreach ($stages as $s) {
            $arr = (array) $s;
            $pid = (string) $arr['pipeline_id'];
            $stagesByPipeline[$pid][] = $arr;
        }

        $result = [];
        foreach ($pipelines as $p) {
            $pArr = (array) $p;
            $pid = (string) $pArr['id'];
            $result[] = [
                'pipeline' => $pArr,
                'stages' => $stagesByPipeline[$pid] ?? [],
            ];
        }

        return $result;
    }

    public function resolveLeadMode(string $companyId, ?string $pipelineId = null): string
    {
        $pipeline = $pipelineId !== null
            ? $this->findPipelineById($companyId, $pipelineId)
            : $this->findDefaultPipeline($companyId);

        $raw = $pipeline !== null ? (string) ($pipeline['lead_mode'] ?? LeadMode::Optional->value) : LeadMode::Optional->value;

        return LeadMode::tryFrom($raw)?->value ?? LeadMode::Optional->value;
    }
}
