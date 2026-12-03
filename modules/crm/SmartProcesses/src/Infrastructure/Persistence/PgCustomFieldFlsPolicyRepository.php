<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldFlsPolicyRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class PgCustomFieldFlsPolicyRepository implements CustomFieldFlsPolicyRepository
{
    private const string COLUMNS = <<<'SQL'
        id::text AS id, company_id::text AS company_id, entity_type_key, field_uid, role_id::text AS role_id,
        read_access, write_access, query_access, export_mcp_rag_access, mask_strategy
        SQL;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public function listForEntityAndRole(string $companyId, string $entityTypeKey, string $roleId): array
    {
        $rows = $this->connection()->select(
            'SELECT '.self::COLUMNS.'
             FROM smart_process.custom_field_fls_policies
             WHERE company_id = ?::uuid AND entity_type_key = ? AND role_id = ?::uuid
             ORDER BY field_uid ASC',
            [$companyId, $entityTypeKey, $roleId],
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

    public function listForEntity(string $companyId, string $entityTypeKey): array
    {
        $rows = $this->connection()->select(
            'SELECT '.self::COLUMNS.'
             FROM smart_process.custom_field_fls_policies
             WHERE company_id = ?::uuid AND entity_type_key = ?
             ORDER BY role_id ASC, field_uid ASC',
            [$companyId, $entityTypeKey],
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

    public function upsertPolicy(array $policy): array
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO smart_process.custom_field_fls_policies
                (id, company_id, entity_type_key, field_uid, role_id,
                 read_access, write_access, query_access, export_mcp_rag_access, mask_strategy)
             VALUES (?::uuid, ?::uuid, ?, ?, ?::uuid, ?, ?, ?, ?, ?)
             ON CONFLICT (company_id, entity_type_key, field_uid, role_id) DO UPDATE
                SET read_access = EXCLUDED.read_access,
                    write_access = EXCLUDED.write_access,
                    query_access = EXCLUDED.query_access,
                    export_mcp_rag_access = EXCLUDED.export_mcp_rag_access,
                    mask_strategy = EXCLUDED.mask_strategy
             RETURNING '.self::COLUMNS,
            [
                $policy['id'],
                $policy['company_id'],
                $policy['entity_type_key'],
                $policy['field_uid'],
                $policy['role_id'],
                $policy['read_access'],
                $policy['write_access'],
                $policy['query_access'],
                $policy['export_mcp_rag_access'],
                $policy['mask_strategy'],
            ],
            false,
        );

        return is_object($row) ? self::hydrate($row) : $policy;
    }

    /**
     * @return array{id: string, company_id: string, entity_type_key: string, field_uid: string, role_id: string, read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy: ?string}
     */
    private static function hydrate(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'company_id' => (string) $row->company_id,
            'entity_type_key' => (string) $row->entity_type_key,
            'field_uid' => (string) $row->field_uid,
            'role_id' => (string) $row->role_id,
            'read_access' => (string) $row->read_access,
            'write_access' => (string) $row->write_access,
            'query_access' => (string) $row->query_access,
            'export_mcp_rag_access' => (string) $row->export_mcp_rag_access,
            'mask_strategy' => isset($row->mask_strategy) ? (string) $row->mask_strategy : null,
        ];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
