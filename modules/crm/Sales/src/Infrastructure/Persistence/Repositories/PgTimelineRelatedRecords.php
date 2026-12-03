<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Sales\Application\Timeline\Ports\TimelineRelatedRecordsPort;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use Illuminate\Database\ConnectionInterface;

final class PgTimelineRelatedRecords implements TimelineRelatedRecordsPort
{
    public function related(ConnectionInterface $db, string $company, TimelineTarget $target, array $include): array
    {
        $rows = $db->select(<<<'SQL'
            WITH args AS (SELECT CAST(? AS uuid) AS company_id, CAST(? AS text) AS entity_type, CAST(? AS uuid) AS entity_id)
            SELECT DISTINCT r.entity_type, r.entity_id FROM args a CROSS JOIN LATERAL (
                SELECT 'contact' AS entity_type, c.crm_contact_id AS entity_id FROM crm.crm_contact_company c
                    WHERE a.entity_type = 'company' AND c.company_id = a.company_id AND c.crm_company_id = a.entity_id
                      AND c.is_active AND c.archived_at IS NULL
                UNION ALL
                SELECT 'company', c.crm_company_id FROM crm.crm_contact_company c
                    WHERE a.entity_type = 'contact' AND c.company_id = a.company_id AND c.crm_contact_id = a.entity_id
                      AND c.is_active AND c.archived_at IS NULL
                UNION ALL
                SELECT 'contact', c.crm_contact_id FROM crm.crm_deal_contacts c
                    WHERE a.entity_type = 'deal' AND c.company_id = a.company_id AND c.deal_id = a.entity_id
                UNION ALL
                SELECT 'company', d.crm_company_id FROM crm.crm_deals d
                    WHERE a.entity_type = 'deal' AND d.company_id = a.company_id AND d.id = a.entity_id
                UNION ALL
                SELECT 'contact', l.contact_id FROM crm.crm_leads l
                    WHERE a.entity_type = 'lead' AND l.company_id = a.company_id AND l.id = a.entity_id
                UNION ALL
                SELECT 'company', l.crm_company_id FROM crm.crm_leads l
                    WHERE a.entity_type = 'lead' AND l.company_id = a.company_id AND l.id = a.entity_id
            ) r WHERE r.entity_id IS NOT NULL AND r.entity_type = ANY (CAST(? AS text[]))
            ORDER BY r.entity_type, r.entity_id LIMIT 49
            SQL, [$company, $target->type, $target->id, '{'.implode(',', $include).'}'], false);

        return array_map(static fn (object $row): TimelineTarget => new TimelineTarget($row->entity_type, $row->entity_id), $rows);
    }
}
