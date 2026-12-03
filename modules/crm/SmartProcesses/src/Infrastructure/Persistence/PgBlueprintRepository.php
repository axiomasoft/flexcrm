<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\BlueprintRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class PgBlueprintRepository implements BlueprintRepository
{
    private const string COLUMNS = <<<'SQL'
        id::text AS id, company_id::text AS company_id, blueprint_kind, title,
        spec::text AS spec, created_at::text AS created_at, updated_at::text AS updated_at
        SQL;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public function findById(string $companyId, string $blueprintId): ?array
    {
        $row = $this->connection()->selectOne(
            'SELECT '.self::COLUMNS.'
             FROM smart_process.blueprints
             WHERE company_id = ?::uuid AND id = ?::uuid',
            [$companyId, $blueprintId],
            false,
        );

        return is_object($row) ? self::hydrate($row) : null;
    }

    public function listByKind(string $companyId, ?string $blueprintKind = null): array
    {
        $sql = 'SELECT '.self::COLUMNS.'
                FROM smart_process.blueprints
                WHERE company_id = ?::uuid';
        $bindings = [$companyId];
        if ($blueprintKind !== null) {
            $sql .= ' AND blueprint_kind = ?';
            $bindings[] = $blueprintKind;
        }
        $sql .= ' ORDER BY title ASC, id ASC';

        $rows = $this->connection()->select($sql, $bindings, false);
        $result = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $result[] = self::hydrate($row);
            }
        }

        return $result;
    }

    public function insert(array $blueprint): array
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO smart_process.blueprints
                (id, company_id, blueprint_kind, title, spec)
             VALUES (?::uuid, ?::uuid, ?, ?, ?::jsonb)
             RETURNING '.self::COLUMNS,
            [
                $blueprint['id'],
                $blueprint['company_id'],
                $blueprint['blueprint_kind'],
                $blueprint['title'],
                json_encode($blueprint['spec'] === [] ? (object) [] : $blueprint['spec'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ],
            false,
        );

        return is_object($row) ? self::hydrate($row) : $blueprint;
    }

    /**
     * @return array{id: string, company_id: string, blueprint_kind: string, title: string, spec: array<string, mixed>, created_at: string, updated_at: string}
     */
    private static function hydrate(object $row): array
    {
        $decoded = json_decode((string) ($row->spec ?? '{}'), true, 64, JSON_THROW_ON_ERROR);

        return [
            'id' => (string) $row->id,
            'company_id' => (string) $row->company_id,
            'blueprint_kind' => (string) $row->blueprint_kind,
            'title' => (string) $row->title,
            'spec' => is_array($decoded) ? $decoded : [],
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
