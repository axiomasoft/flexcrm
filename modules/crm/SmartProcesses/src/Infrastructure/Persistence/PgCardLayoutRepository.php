<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CardLayoutRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class PgCardLayoutRepository implements CardLayoutRepository
{
    private const string COLUMNS = <<<'SQL'
        id::text AS id, company_id::text AS company_id, entity_type,
        pipeline_id::text AS pipeline_id, active_role_id::text AS active_role_id,
        tabs_schema::text AS tabs_schema, kanban_preview_fields::text AS kanban_preview_fields,
        quick_create_fields::text AS quick_create_fields, guest_safe_fields::text AS guest_safe_fields,
        updated_at::text AS updated_at
        SQL;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public function findBestMatch(
        string $companyId,
        string $entityType,
        ?string $pipelineId,
        ?string $activeRoleId,
    ): ?array {
        $row = $this->connection()->selectOne(
            'SELECT '.self::COLUMNS.'
             FROM smart_process.card_layouts
             WHERE company_id = ?::uuid
               AND entity_type = ?
               AND (pipeline_id IS NULL OR pipeline_id = ?::uuid)
               AND (active_role_id IS NULL OR active_role_id = ?::uuid)
             ORDER BY
               (CASE WHEN pipeline_id IS NOT NULL THEN 0 ELSE 2 END)
               + (CASE WHEN active_role_id IS NOT NULL THEN 0 ELSE 1 END) ASC
             LIMIT 1',
            [$companyId, $entityType, $pipelineId, $activeRoleId],
            false,
        );

        return is_object($row) ? self::hydrate($row) : null;
    }

    public function upsert(array $layout): array
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO smart_process.card_layouts
                (id, company_id, entity_type, pipeline_id, active_role_id,
                 tabs_schema, kanban_preview_fields, quick_create_fields, guest_safe_fields)
             VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?::jsonb, ?::jsonb, ?::jsonb, ?::jsonb)
             ON CONFLICT (company_id, entity_type, pipeline_id, active_role_id) DO UPDATE
                SET tabs_schema = EXCLUDED.tabs_schema,
                    kanban_preview_fields = EXCLUDED.kanban_preview_fields,
                    quick_create_fields = EXCLUDED.quick_create_fields,
                    guest_safe_fields = EXCLUDED.guest_safe_fields,
                    updated_at = pg_catalog.clock_timestamp()
             RETURNING '.self::COLUMNS,
            [
                $layout['id'],
                $layout['company_id'],
                $layout['entity_type'],
                $layout['pipeline_id'],
                $layout['active_role_id'],
                json_encode($layout['tabs_schema'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                json_encode($layout['kanban_preview_fields'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                json_encode($layout['quick_create_fields'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                json_encode($layout['guest_safe_fields'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ],
            false,
        );

        return is_object($row) ? self::hydrate($row) : $layout;
    }

    public function listForEntityType(string $companyId, string $entityType): array
    {
        $rows = $this->connection()->select(
            'SELECT '.self::COLUMNS.'
             FROM smart_process.card_layouts
             WHERE company_id = ?::uuid AND entity_type = ?
             ORDER BY pipeline_id NULLS FIRST, active_role_id NULLS FIRST',
            [$companyId, $entityType],
            false,
        );

        $result = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $result[] = self::hydrate($row);
            }
        }

        return $result;
    }

    /**
     * @return array{id: string, company_id: string, entity_type: string, pipeline_id: ?string, active_role_id: ?string, tabs_schema: list<array<string, mixed>>, kanban_preview_fields: list<string>, quick_create_fields: list<string>, guest_safe_fields: list<string>, updated_at: string}
     */
    private static function hydrate(object $row): array
    {
        $tabs = json_decode((string) ($row->tabs_schema ?? '[]'), true, 64, JSON_THROW_ON_ERROR);
        $kanban = json_decode((string) ($row->kanban_preview_fields ?? '[]'), true, 32, JSON_THROW_ON_ERROR);
        $quick = json_decode((string) ($row->quick_create_fields ?? '[]'), true, 32, JSON_THROW_ON_ERROR);
        $guest = json_decode((string) ($row->guest_safe_fields ?? '[]'), true, 32, JSON_THROW_ON_ERROR);

        return [
            'id' => (string) $row->id,
            'company_id' => (string) $row->company_id,
            'entity_type' => (string) $row->entity_type,
            'pipeline_id' => isset($row->pipeline_id) ? (string) $row->pipeline_id : null,
            'active_role_id' => isset($row->active_role_id) ? (string) $row->active_role_id : null,
            'tabs_schema' => is_array($tabs) ? array_values($tabs) : [],
            'kanban_preview_fields' => self::stringList($kanban),
            'quick_create_fields' => self::stringList($quick),
            'guest_safe_fields' => self::stringList($guest),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
