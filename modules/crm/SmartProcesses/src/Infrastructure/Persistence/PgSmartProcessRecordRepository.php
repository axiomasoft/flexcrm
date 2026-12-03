<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessRecordRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class PgSmartProcessRecordRepository implements SmartProcessRecordRepository
{
    private const string COLUMNS = <<<'SQL'
        id::text AS id, company_id::text AS company_id, process_type_id::text AS process_type_id,
        pipeline_id::text AS pipeline_id, stage_id::text AS stage_id, owner_user_id::text AS owner_user_id,
        title, custom_fields::text AS custom_fields, version,
        created_at::text AS created_at, updated_at::text AS updated_at
        SQL;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public function findById(string $companyId, string $processTypeId, string $recordId): ?array
    {
        $row = $this->connection()->selectOne(
            'SELECT '.self::COLUMNS.'
             FROM smart_process.records
             WHERE company_id = ?::uuid AND process_type_id = ?::uuid AND id = ?::uuid',
            [$companyId, $processTypeId, $recordId],
            false,
        );

        return is_object($row) ? self::hydrate($row) : null;
    }

    public function findByIds(string $companyId, string $processTypeId, array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }

        $pgArray = '{'.implode(',', $recordIds).'}';
        $rows = $this->connection()->select(
            'SELECT '.self::COLUMNS.'
             FROM smart_process.records
             WHERE company_id = ?::uuid AND process_type_id = ?::uuid AND id = ANY (?::uuid[])',
            [$companyId, $processTypeId, $pgArray],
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

    public function listByProcessType(string $companyId, string $processTypeId, int $limit, int $offset = 0): array
    {
        $countRow = $this->connection()->selectOne(
            'SELECT COUNT(*)::bigint AS total
             FROM smart_process.records
             WHERE company_id = ?::uuid AND process_type_id = ?::uuid',
            [$companyId, $processTypeId],
            false,
        );
        $total = (is_object($countRow) && property_exists($countRow, 'total')) ? (int) $countRow->total : 0;

        if ($total === 0) {
            return ['rows' => [], 'total' => 0];
        }

        $rows = $this->connection()->select(
            'SELECT '.self::COLUMNS.'
             FROM smart_process.records
             WHERE company_id = ?::uuid AND process_type_id = ?::uuid
             ORDER BY id ASC
             LIMIT ? OFFSET ?',
            [$companyId, $processTypeId, $limit, $offset],
            false,
        );

        $result = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $result[] = self::hydrate($row);
            }
        }

        return ['rows' => $result, 'total' => $total];
    }

    public function insert(array $record): array
    {
        $cfJson = json_encode(
            $record['custom_fields'] === [] ? (object) [] : $record['custom_fields'],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $row = $this->connection()->selectOne(
            'INSERT INTO smart_process.records
                (id, company_id, process_type_id, pipeline_id, stage_id, owner_user_id, title, custom_fields, version)
             VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::jsonb, ?)
             RETURNING '.self::COLUMNS,
            [
                $record['id'],
                $record['company_id'],
                $record['process_type_id'],
                $record['pipeline_id'],
                $record['stage_id'],
                $record['owner_user_id'],
                $record['title'],
                $cfJson,
                $record['version'],
            ],
            false,
        );

        return is_object($row) ? self::hydrate($row) : $record;
    }

    public function update(string $companyId, string $recordId, int $expectedVersion, array $patch): ?array
    {
        $sets = ['version = version + 1', 'updated_at = pg_catalog.clock_timestamp()'];
        $bindings = [];

        if (array_key_exists('title', $patch)) {
            $sets[] = 'title = ?';
            $bindings[] = $patch['title'];
        }
        if (array_key_exists('owner_user_id', $patch)) {
            $sets[] = 'owner_user_id = ?::uuid';
            $bindings[] = $patch['owner_user_id'];
        }
        if (array_key_exists('custom_fields', $patch)) {
            $sets[] = 'custom_fields = ?::jsonb';
            $bindings[] = json_encode(
                $patch['custom_fields'] === [] ? (object) [] : $patch['custom_fields'],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        }

        $bindings[] = $companyId;
        $bindings[] = $recordId;
        $bindings[] = $expectedVersion;

        $row = $this->connection()->selectOne(
            'UPDATE smart_process.records
             SET '.implode(', ', $sets).'
             WHERE company_id = ?::uuid AND id = ?::uuid AND version = ?
             RETURNING '.self::COLUMNS,
            $bindings,
            false,
        );

        return is_object($row) ? self::hydrate($row) : null;
    }

    public function updateStage(
        string $companyId,
        string $recordId,
        int $expectedVersion,
        string $stageId,
        ?string $pipelineId = null,
    ): ?array {
        $row = $this->connection()->selectOne(
            'UPDATE smart_process.records
             SET stage_id = ?::uuid,
                 pipeline_id = COALESCE(?::uuid, pipeline_id),
                 version = version + 1,
                 updated_at = pg_catalog.clock_timestamp()
             WHERE company_id = ?::uuid AND id = ?::uuid AND version = ?
             RETURNING '.self::COLUMNS,
            [$stageId, $pipelineId, $companyId, $recordId, $expectedVersion],
            false,
        );

        return is_object($row) ? self::hydrate($row) : null;
    }

    public function delete(string $companyId, string $processTypeId, string $recordId): bool
    {
        $deleted = $this->connection()->delete(
            'DELETE FROM smart_process.records
             WHERE company_id = ?::uuid AND process_type_id = ?::uuid AND id = ?::uuid',
            [$companyId, $processTypeId, $recordId],
        );

        return $deleted > 0;
    }

    /**
     * @return array{id: string, company_id: string, process_type_id: string, pipeline_id: ?string, stage_id: ?string, owner_user_id: string, title: string, custom_fields: array<string, mixed>, version: int, created_at: string, updated_at: string}
     */
    private static function hydrate(object $row): array
    {
        $decoded = json_decode((string) ($row->custom_fields ?? '{}'), true, 64, JSON_THROW_ON_ERROR);

        return [
            'id' => (string) $row->id,
            'company_id' => (string) $row->company_id,
            'process_type_id' => (string) $row->process_type_id,
            'pipeline_id' => isset($row->pipeline_id) ? (string) $row->pipeline_id : null,
            'stage_id' => isset($row->stage_id) ? (string) $row->stage_id : null,
            'owner_user_id' => (string) $row->owner_user_id,
            'title' => (string) $row->title,
            'custom_fields' => is_array($decoded) ? $decoded : [],
            'version' => (int) ($row->version ?? 1),
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
