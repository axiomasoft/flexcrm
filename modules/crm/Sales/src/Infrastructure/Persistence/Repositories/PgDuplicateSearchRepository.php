<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Contracts\DuplicateSearchRepository;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use InvalidArgumentException;

final readonly class PgDuplicateSearchRepository implements DuplicateSearchRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function search(RecordType $type, string $company, array $probe): array
    {
        [$table, $name] = match ($type) {
            RecordType::Company => ['crm.crm_companies', 'normalized_name'],
            RecordType::Contact => ['crm.crm_contacts', 'normalized_full_name'],
            default => throw new InvalidArgumentException('Unsupported duplicate entity.'),
        };
        $db = $this->database->connection();
        $legs = [];
        $bindings = [];
        foreach (['inn' => 80, 'ogrn' => 100, 'domain_root' => 80] as $signal => $score) {
            if ($type === RecordType::Company && isset($probe[$signal])) {
                $legs[] = "SELECT id, '{$signal}' AS signal, {$score} AS score FROM {$table}
                    WHERE company_id = ? AND {$signal} = ? AND archived_at IS NULL AND merged_into_id IS NULL";
                array_push($bindings, $company, $probe[$signal]);
            }
        }
        if ($type === RecordType::Company && isset($probe['inn'], $probe['kpp'])) {
            $legs[] = "SELECT id, 'inn_kpp' AS signal, 95 AS score FROM {$table}
                WHERE company_id = ? AND inn = ? AND kpp = ? AND archived_at IS NULL AND merged_into_id IS NULL";
            array_push($bindings, $company, $probe['inn'], $probe['kpp']);
        }
        foreach (['phone', 'email'] as $channel) {
            if (isset($probe['primary_'.$channel])) {
                $legs[] = 'SELECT owner_id AS id, ?::text AS signal, 90 AS score FROM crm.crm_contact_channels
                    WHERE company_id = ? AND channel_type = ? AND normalized_value = ?
                      AND owner_type = ? AND archived_at IS NULL';
                array_push($bindings, $channel, $company, $channel, $probe['primary_'.$channel], $type->value);
            }
        }
        $oldThreshold = null;
        if (isset($probe['name'])) {
            $oldThreshold = $db->scalar("SELECT pg_catalog.current_setting('pg_trgm.similarity_threshold', true)", [], false);
            $db->selectOne("SELECT pg_catalog.set_config('pg_trgm.similarity_threshold', '0.45', true)", [], false);
            $legs[] = "SELECT id, 'name' AS signal, floor(ext.similarity({$name}, ?) * 100)::int AS score
                FROM {$table} WHERE company_id = ? AND {$name} OPERATOR(ext.%) ?
                    AND ext.similarity({$name}, ?) >= 0.45 AND archived_at IS NULL AND merged_into_id IS NULL";
            array_push($bindings, $probe['name'], $company, $probe['name'], $probe['name']);
        }

        if ($legs === []) {
            return [];
        }
        $union = implode(' UNION ALL ', $legs);
        try {
            $rows = $db->select(<<<SQL
                SELECT entity.*, hits.score AS match_score, hits.signals AS match_signals,
                    dept.name AS owner_department_name
                FROM (
                    SELECT id, max(score) AS score, jsonb_agg(DISTINCT signal ORDER BY signal) AS signals
                    FROM ({$union}) AS matches GROUP BY id
                ) AS hits
                JOIN {$table} AS entity ON entity.id = hits.id
                LEFT JOIN org.org_departments AS dept
                    ON dept.id = entity.owner_department_id
                    AND dept.company_id = entity.company_id
                    AND dept.deleted_at IS NULL
                WHERE entity.company_id = ? AND entity.archived_at IS NULL AND entity.merged_into_id IS NULL
                ORDER BY hits.score DESC, entity.id LIMIT 30
                SQL, [...$bindings, $company], false);
        } finally {
            if ($oldThreshold !== null) {
                $db->selectOne("SELECT pg_catalog.set_config('pg_trgm.similarity_threshold', ?, true)", [$oldThreshold ?: '0.3'], false);
            }
        }

        return array_map(static function (object $row): array {
            $ownerDepartmentName = $row->owner_department_name !== null ? (string) $row->owner_department_name : null;
            $record = (array) $row;
            unset($record['match_score'], $record['match_signals'], $record['owner_department_name']);

            return [
                'record' => $record,
                'score' => (int) $row->match_score,
                'signals' => json_decode((string) $row->match_signals, true, flags: JSON_THROW_ON_ERROR),
                'owner_department_name' => $ownerDepartmentName,
            ];
        }, $rows);
    }
}
