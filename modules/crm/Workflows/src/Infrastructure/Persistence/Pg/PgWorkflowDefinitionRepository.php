<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg;

use Closure;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowDefinitionRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinition;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinitionVersion;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `workflows.definitions` and `workflows.definition_versions`.
 */
final readonly class PgWorkflowDefinitionRepository implements WorkflowDefinitionRepository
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

    public function findById(string $companyId, string $definitionId): ?WorkflowDefinition
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM workflows.definitions WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1',
            [$companyId, $definitionId],
            false,
        );

        return $row !== null ? $this->hydrateDefinition((array) $row) : null;
    }

    public function findByCode(string $companyId, string $code): ?WorkflowDefinition
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM workflows.definitions WHERE company_id = ?::uuid AND code = ? LIMIT 1',
            [$companyId, $code],
            false,
        );

        return $row !== null ? $this->hydrateDefinition((array) $row) : null;
    }

    public function listActive(string $companyId, ?string $entityType = null, int $limit = 50): array
    {
        $sql = "SELECT * FROM workflows.definitions WHERE company_id = ?::uuid AND status = 'active'";
        $bindings = [$companyId];
        if ($entityType !== null && $entityType !== '') {
            $sql .= ' AND entity_type = ?';
            $bindings[] = $entityType;
        }
        $sql .= ' ORDER BY code ASC LIMIT ?';
        $bindings[] = max(1, min(200, $limit));

        $rows = ($this->connection)()->select($sql, $bindings, false);

        return array_map(fn (mixed $r): WorkflowDefinition => $this->hydrateDefinition((array) $r), $rows);
    }

    public function findActiveVersion(string $companyId, string $definitionId): ?WorkflowDefinitionVersion
    {
        $row = ($this->connection)()->selectOne(
            <<<'SQL'
            SELECT v.*
            FROM workflows.definition_versions v
            JOIN workflows.definitions d ON d.id = v.definition_id AND d.company_id = v.company_id
            WHERE v.company_id = ?::uuid AND v.definition_id = ?::uuid AND v.version_no = d.active_version
            LIMIT 1
            SQL,
            [$companyId, $definitionId],
            false,
        );

        return $row !== null ? $this->hydrateVersion((array) $row) : null;
    }

    public function saveDefinitionWithDraftVersion(
        WorkflowDefinition $definition,
        WorkflowDefinitionVersion $version,
    ): WorkflowDefinitionVersion {
        $db = ($this->connection)();
        $db->statement(
            <<<'SQL'
            INSERT INTO workflows.definitions (id, company_id, code, title, entity_type, active_version, status)
            VALUES (?::uuid, ?::uuid, ?, ?, ?, ?, ?)
            ON CONFLICT (company_id, code) DO UPDATE SET
                title = EXCLUDED.title,
                entity_type = EXCLUDED.entity_type,
                updated_at = pg_catalog.clock_timestamp()
            SQL,
            [
                $definition->id,
                $definition->companyId,
                $definition->code,
                $definition->title,
                $definition->entityType,
                $definition->activeVersion,
                $definition->status,
            ],
        );

        $db->statement(
            <<<'SQL'
            INSERT INTO workflows.definition_versions (
                id, company_id, definition_id, version_no, status, runtime_backend, graph_json, graph_hash, max_rework_rounds
            ) VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?::jsonb, ?, ?)
            SQL,
            [
                $version->id,
                $version->companyId,
                $version->definitionId,
                $version->versionNo,
                $version->status,
                $version->runtimeBackend,
                json_encode($version->graphJson, JSON_THROW_ON_ERROR),
                $version->graphHash,
                $version->maxReworkRounds,
            ],
        );

        return $version;
    }

    /**
     * @param array<string, mixed> $d
     */
    private function hydrateDefinition(array $d): WorkflowDefinition
    {
        return new WorkflowDefinition(
            id: (string) ($d['id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            code: (string) ($d['code'] ?? ''),
            title: (string) ($d['title'] ?? ''),
            entityType: (string) ($d['entity_type'] ?? ''),
            activeVersion: (int) ($d['active_version'] ?? 1),
            status: (string) ($d['status'] ?? 'active'),
        );
    }

    /**
     * @param array<string, mixed> $d
     */
    private function hydrateVersion(array $d): WorkflowDefinitionVersion
    {
        /** @var array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $graph */
        $graph = is_string($d['graph_json'] ?? null)
            ? (json_decode($d['graph_json'], true) ?: ['nodes' => [], 'edges' => []])
            : (is_array($d['graph_json'] ?? null) ? $d['graph_json'] : ['nodes' => [], 'edges' => []]);

        return new WorkflowDefinitionVersion(
            id: (string) ($d['id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            definitionId: (string) ($d['definition_id'] ?? ''),
            versionNo: (int) ($d['version_no'] ?? 1),
            status: (string) ($d['status'] ?? 'draft'),
            runtimeBackend: (string) ($d['runtime_backend'] ?? 'pg_dag'),
            graphJson: $graph,
            graphHash: (string) ($d['graph_hash'] ?? ''),
            maxReworkRounds: (int) ($d['max_rework_rounds'] ?? 10),
            publishedBy: isset($d['published_by']) && is_string($d['published_by']) ? $d['published_by'] : null,
            publishedAtIso: isset($d['published_at']) && is_string($d['published_at']) ? $d['published_at'] : null,
        );
    }
}
