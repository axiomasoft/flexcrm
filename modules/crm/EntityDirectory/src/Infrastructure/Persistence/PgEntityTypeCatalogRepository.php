<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityTypeCatalogRepository;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 adapter of `entities.entity_type_catalog` (runtime tier of the EntityTypeRegistry).
 *
 * Registering a runtime type is a single `INSERT ... ON CONFLICT (type_key) DO NOTHING`: 0 DDL, 0 per-type tables.
 * Company visibility is enforced by the InitPlan RLS policies (`company_id IS NULL` rows are account-wide).
 */
final readonly class PgEntityTypeCatalogRepository implements EntityTypeCatalogRepository
{
    private const string COLUMNS = <<<'SQL'
        c.type_key, c.source_kind, c.capability_prefix, c.company_id::text AS company_id, c.is_active,
        c.schema_version, c.owner_cell, c.owner_module, c.title_singular, c.title_plural, c.tariff_slot,
        c.requires_app_seat, c.capabilities_json::text AS capabilities_json, c.created_by_actor_id::text AS created_by_actor_id
        SQL;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public function listActive(?string $companyId): array
    {
        $rows = $this->connection()->select(
            'SELECT '.self::COLUMNS.'
             FROM entities.entity_type_catalog AS c
             WHERE c.is_active = true AND (c.company_id IS NULL OR c.company_id = ?::uuid)
             ORDER BY c.type_key',
            [$companyId],
            false,
        );

        $records = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $records[] = self::hydrate($row);
            }
        }

        return $records;
    }

    public function find(string $typeKey): ?array
    {
        $row = $this->connection()->selectOne(
            'SELECT '.self::COLUMNS.' FROM entities.entity_type_catalog AS c WHERE c.type_key = ?',
            [$typeKey],
            false,
        );

        return is_object($row) ? self::hydrate($row) : null;
    }

    public function findActiveForCompany(array $typeKeys, ?string $companyId): array
    {
        $keys = [];
        foreach ($typeKeys as $typeKey) {
            if (! is_string($typeKey) || preg_match(EntityTypeKey::PATTERN, $typeKey) !== 1 || isset($keys[$typeKey])) {
                continue;
            }
            $keys[$typeKey] = true;
        }
        if ($keys === []) {
            return [];
        }

        $rows = $this->connection()->select(
            'SELECT '.self::COLUMNS.'
             FROM entities.entity_type_catalog AS c
             WHERE c.type_key = ANY (?::text[])
               AND c.is_active = true
               AND (c.company_id IS NULL OR c.company_id = ?::uuid)',
            ['{'.implode(',', array_keys($keys)).'}', $companyId],
            false,
        );

        $records = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $records[] = self::hydrate($row);
            }
        }

        return $records;
    }

    public function insert(array $record): array
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO entities.entity_type_catalog AS c
                (type_key, source_kind, capability_prefix, company_id, is_active, schema_version, owner_cell, owner_module,
                 title_singular, title_plural, tariff_slot, requires_app_seat, capabilities_json, created_by_actor_id)
             VALUES (?, ?, ?, ?::uuid, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::uuid)
             ON CONFLICT (type_key) DO NOTHING
             RETURNING '.self::COLUMNS,
            [
                $record['type_key'],
                $record['source_kind'],
                $record['capability_prefix'],
                $record['company_id'],
                $record['is_active'],
                $record['schema_version'],
                $record['owner_cell'],
                $record['owner_module'],
                $record['title_singular'],
                $record['title_plural'],
                $record['tariff_slot'],
                $record['requires_app_seat'],
                json_encode($record['capabilities'] === [] ? (object) [] : $record['capabilities'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $record['created_by_actor_id'],
            ],
            false,
        );

        if (! is_object($row)) {
            return ['record' => $record, 'created' => false];
        }

        return ['record' => self::hydrate($row), 'created' => true];
    }

    /**
     * @return array{type_key: string, source_kind: string, capability_prefix: string, company_id: ?string, is_active: bool, schema_version: int, owner_cell: string, owner_module: string, title_singular: string, title_plural: string, tariff_slot: ?string, requires_app_seat: bool, capabilities: array<string, mixed>, created_by_actor_id: ?string}
     */
    private static function hydrate(object $row): array
    {
        $capabilities = json_decode((string) ($row->capabilities_json ?? '{}'), true, 32, JSON_THROW_ON_ERROR);

        return [
            'type_key' => (string) $row->type_key,
            'source_kind' => (string) $row->source_kind,
            'capability_prefix' => (string) $row->capability_prefix,
            'company_id' => isset($row->company_id) ? (string) $row->company_id : null,
            'is_active' => self::bool($row->is_active ?? false),
            'schema_version' => (int) ($row->schema_version ?? 1),
            'owner_cell' => (string) $row->owner_cell,
            'owner_module' => (string) $row->owner_module,
            'title_singular' => (string) $row->title_singular,
            'title_plural' => (string) $row->title_plural,
            'tariff_slot' => isset($row->tariff_slot) ? (string) $row->tariff_slot : null,
            'requires_app_seat' => self::bool($row->requires_app_seat ?? false),
            'capabilities' => is_array($capabilities) ? $capabilities : [],
            'created_by_actor_id' => isset($row->created_by_actor_id) ? (string) $row->created_by_actor_id : null,
        ];
    }

    private static function bool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
