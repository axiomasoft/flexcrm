<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class PgSmartProcessTypeRepository implements SmartProcessTypeRepository
{
    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public function listByCompany(string $companyId): array
    {
        $rows = $this->connection()->select(
            'SELECT id::text AS id, company_id::text AS company_id, slug, entity_type_key, title, schema_version,
                    created_at::text AS created_at, updated_at::text AS updated_at
             FROM smart_process.process_types
             WHERE company_id = ?::uuid
             ORDER BY slug ASC',
            [$companyId],
            false,
        );

        $result = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $result[] = self::hydrateType($row);
            }
        }

        return $result;
    }

    public function findBySlug(string $companyId, string $slug): ?array
    {
        $row = $this->connection()->selectOne(
            'SELECT id::text AS id, company_id::text AS company_id, slug, entity_type_key, title, schema_version,
                    created_at::text AS created_at, updated_at::text AS updated_at
             FROM smart_process.process_types
             WHERE company_id = ?::uuid AND slug = ?',
            [$companyId, $slug],
            false,
        );

        return is_object($row) ? self::hydrateType($row) : null;
    }

    public function findById(string $companyId, string $id): ?array
    {
        $row = $this->connection()->selectOne(
            'SELECT id::text AS id, company_id::text AS company_id, slug, entity_type_key, title, schema_version,
                    created_at::text AS created_at, updated_at::text AS updated_at
             FROM smart_process.process_types
             WHERE company_id = ?::uuid AND id = ?::uuid',
            [$companyId, $id],
            false,
        );

        return is_object($row) ? self::hydrateType($row) : null;
    }

    public function upsertType(array $type): array
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO smart_process.process_types
                (id, company_id, slug, entity_type_key, title, schema_version)
             VALUES (?::uuid, ?::uuid, ?, ?, ?, ?)
             ON CONFLICT (company_id, slug) DO UPDATE
                SET title = EXCLUDED.title,
                    schema_version = EXCLUDED.schema_version,
                    updated_at = pg_catalog.clock_timestamp()
             RETURNING id::text AS id, company_id::text AS company_id, slug, entity_type_key, title, schema_version,
                       created_at::text AS created_at, updated_at::text AS updated_at',
            [
                $type['id'],
                $type['company_id'],
                $type['slug'],
                $type['entity_type_key'],
                $type['title'],
                $type['schema_version'],
            ],
            false,
        );

        return is_object($row) ? self::hydrateType($row) : $type;
    }

    public function listPipelines(string $companyId, string $processTypeId): array
    {
        $rows = $this->connection()->select(
            'SELECT id::text AS id, company_id::text AS company_id, process_type_id::text AS process_type_id,
                    title, is_default, sort_order
             FROM smart_process.pipelines
             WHERE company_id = ?::uuid AND process_type_id = ?::uuid
             ORDER BY sort_order ASC, id ASC',
            [$companyId, $processTypeId],
            false,
        );

        $result = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $result[] = self::hydratePipeline($row);
            }
        }

        return $result;
    }

    public function upsertPipeline(array $pipeline): array
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO smart_process.pipelines
                (id, company_id, process_type_id, title, is_default, sort_order)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?)
             ON CONFLICT (id) DO UPDATE
                SET title = EXCLUDED.title,
                    is_default = EXCLUDED.is_default,
                    sort_order = EXCLUDED.sort_order
             RETURNING id::text AS id, company_id::text AS company_id, process_type_id::text AS process_type_id,
                       title, is_default, sort_order',
            [
                $pipeline['id'],
                $pipeline['company_id'],
                $pipeline['process_type_id'],
                $pipeline['title'],
                $pipeline['is_default'],
                $pipeline['sort_order'],
            ],
            false,
        );

        return is_object($row) ? self::hydratePipeline($row) : $pipeline;
    }

    public function listStages(string $companyId, string $processTypeId, ?string $pipelineId = null): array
    {
        $sql = 'SELECT id::text AS id, company_id::text AS company_id, process_type_id::text AS process_type_id,
                       pipeline_id::text AS pipeline_id, code, title, sort_order, is_terminal,
                       stage_gate_rules::text AS stage_gate_rules
                FROM smart_process.stages
                WHERE company_id = ?::uuid AND process_type_id = ?::uuid';
        $bindings = [$companyId, $processTypeId];

        if ($pipelineId !== null) {
            $sql .= ' AND pipeline_id = ?::uuid';
            $bindings[] = $pipelineId;
        }
        $sql .= ' ORDER BY sort_order ASC, code ASC';

        $rows = $this->connection()->select($sql, $bindings, false);
        $result = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $result[] = self::hydrateStage($row);
            }
        }

        return $result;
    }

    public function findStageById(string $companyId, string $stageId): ?array
    {
        $row = $this->connection()->selectOne(
            'SELECT id::text AS id, company_id::text AS company_id, process_type_id::text AS process_type_id,
                    pipeline_id::text AS pipeline_id, code, title, sort_order, is_terminal,
                    stage_gate_rules::text AS stage_gate_rules
             FROM smart_process.stages
             WHERE company_id = ?::uuid AND id = ?::uuid',
            [$companyId, $stageId],
            false,
        );

        return is_object($row) ? self::hydrateStage($row) : null;
    }

    public function upsertStage(array $stage): array
    {
        $rulesJson = json_encode(
            $stage['stage_gate_rules'] === [] ? (object) [] : $stage['stage_gate_rules'],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $row = $this->connection()->selectOne(
            'INSERT INTO smart_process.stages
                (id, company_id, process_type_id, pipeline_id, code, title, sort_order, is_terminal, stage_gate_rules)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::jsonb)
             ON CONFLICT (company_id, process_type_id, pipeline_id, code) DO UPDATE
                SET title = EXCLUDED.title,
                    sort_order = EXCLUDED.sort_order,
                    is_terminal = EXCLUDED.is_terminal,
                    stage_gate_rules = EXCLUDED.stage_gate_rules
             RETURNING id::text AS id, company_id::text AS company_id, process_type_id::text AS process_type_id,
                       pipeline_id::text AS pipeline_id, code, title, sort_order, is_terminal,
                       stage_gate_rules::text AS stage_gate_rules',
            [
                $stage['id'],
                $stage['company_id'],
                $stage['process_type_id'],
                $stage['pipeline_id'],
                $stage['code'],
                $stage['title'],
                $stage['sort_order'],
                $stage['is_terminal'],
                $rulesJson,
            ],
            false,
        );

        return is_object($row) ? self::hydrateStage($row) : $stage;
    }

    /**
     * @return array{id: string, company_id: string, slug: string, entity_type_key: string, title: string, schema_version: int, created_at: string, updated_at: string}
     */
    private static function hydrateType(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'company_id' => (string) $row->company_id,
            'slug' => (string) $row->slug,
            'entity_type_key' => (string) $row->entity_type_key,
            'title' => (string) $row->title,
            'schema_version' => (int) ($row->schema_version ?? 1),
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    /**
     * @return array{id: string, company_id: string, process_type_id: string, title: string, is_default: bool, sort_order: int}
     */
    private static function hydratePipeline(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'company_id' => (string) $row->company_id,
            'process_type_id' => (string) $row->process_type_id,
            'title' => (string) $row->title,
            'is_default' => self::toBool($row->is_default ?? false),
            'sort_order' => (int) ($row->sort_order ?? 100),
        ];
    }

    /**
     * @return array{id: string, company_id: string, process_type_id: string, pipeline_id: ?string, code: string, title: string, sort_order: int, is_terminal: bool, stage_gate_rules: array<string, mixed>}
     */
    private static function hydrateStage(object $row): array
    {
        $decoded = json_decode((string) ($row->stage_gate_rules ?? '{}'), true, 32, JSON_THROW_ON_ERROR);

        return [
            'id' => (string) $row->id,
            'company_id' => (string) $row->company_id,
            'process_type_id' => (string) $row->process_type_id,
            'pipeline_id' => isset($row->pipeline_id) ? (string) $row->pipeline_id : null,
            'code' => (string) $row->code,
            'title' => (string) $row->title,
            'sort_order' => (int) ($row->sort_order ?? 100),
            'is_terminal' => self::toBool($row->is_terminal ?? false),
            'stage_gate_rules' => is_array($decoded) ? $decoded : [],
        ];
    }

    private static function toBool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
