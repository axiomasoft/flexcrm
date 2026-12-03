<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Sales\Application\Wakeups\Ports\RelationsSweep;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final class PgRelationsSweepRepository implements RelationsSweep
{
    public function batch(ConnectionInterface $db, string $company, ?string $after): array
    {
        $rows = $db->select(<<<'SQL'
            SELECT id, source_type, source_id, target_type, target_id FROM crm.crm_relations
            WHERE company_id = ? AND id > CAST(? AS uuid) AND archived_at IS NULL
            ORDER BY id LIMIT 1000
            SQL, [$company, $after ?? '00000000-0000-0000-0000-000000000000'], false);

        return array_map(static fn (object $row): array => (array) $row, $rows);
    }

    public function existsBatch(ConnectionInterface $db, string $company, array $references): array
    {
        if (count($references) > 500) {
            throw new InvalidArgumentException('An existence lookup accepts up to 500 references.');
        }
        $rows = $db->select(<<<'SQL'
            WITH refs AS (
                SELECT ref.*, CAST(? AS uuid) AS company_id FROM pg_catalog.jsonb_to_recordset(CAST(? AS jsonb))
                    AS ref(entity_type text, entity_id uuid)
            )
            SELECT entity_type || ':' || entity_id::text AS key, CASE entity_type
                WHEN 'company' THEN EXISTS (SELECT 1 FROM crm.crm_companies c WHERE c.company_id = r.company_id AND c.id = r.entity_id AND c.archived_at IS NULL)
                WHEN 'contact' THEN EXISTS (SELECT 1 FROM crm.crm_contacts c WHERE c.company_id = r.company_id AND c.id = r.entity_id AND c.archived_at IS NULL)
                WHEN 'request' THEN EXISTS (SELECT 1 FROM crm.crm_requests c WHERE c.company_id = r.company_id AND c.id = r.entity_id AND c.archived_at IS NULL)
                WHEN 'lead' THEN EXISTS (SELECT 1 FROM crm.crm_leads c WHERE c.company_id = r.company_id AND c.id = r.entity_id AND c.archived_at IS NULL)
                WHEN 'deal' THEN EXISTS (SELECT 1 FROM crm.crm_deals c WHERE c.company_id = r.company_id AND c.id = r.entity_id AND c.archived_at IS NULL)
            END AS present FROM refs r
            SQL, [$company, json_encode(array_values($references), JSON_THROW_ON_ERROR)], false);

        $verified = [];
        foreach ($rows as $row) {
            if (is_bool($row->present)) {
                $verified[$row->key] = $row->present;
            }
        }

        return $verified;
    }

    public function archive(ConnectionInterface $db, string $company, array $relations): void
    {
        $db->update(<<<'SQL'
            UPDATE crm.crm_relations SET archived_at = pg_catalog.statement_timestamp()
            WHERE company_id = ? AND id = ANY (CAST(? AS uuid[])) AND archived_at IS NULL
            SQL, [$company, '{'.implode(',', $relations).'}']);
    }

    public function cursor(ConnectionInterface $db, string $company): ?string
    {
        $locked = $db->scalar(
            "SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended('crm.relations.sweep:' || CAST(? AS text), 6056))",
            [$company], false,
        );
        if ($locked !== true) {
            throw SalesProblems::fromCode('command_in_progress', 409, 'Relations sweep is already running.', true);
        }

        return $db->scalar(<<<'SQL'
            SELECT setting_value #>> '{}' FROM crm.crm_settings
            WHERE company_id = ? AND setting_key = 'crm.relations.sweep_cursor'
            SQL, [$company], false);
    }

    public function saveCursor(ConnectionInterface $db, string $company, ?string $cursor): void
    {
        $db->statement(<<<'SQL'
            INSERT INTO crm.crm_settings (company_id, setting_key, setting_value)
            VALUES (?, 'crm.relations.sweep_cursor', COALESCE(to_jsonb(CAST(? AS text)), 'null'::jsonb))
            ON CONFLICT (company_id, setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value,
                updated_at = pg_catalog.statement_timestamp()
            SQL, [$company, $cursor]);
    }
}
