<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Sales\Application\Timeline\Ports\TimelineReaderPort;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use Illuminate\Database\ConnectionInterface;

final class PgTimelineReader implements TimelineReaderPort
{
    public function page(ConnectionInterface $db, string $company, array $targets, string $actor, array $scopes, ?TimelineCursor $after, array $targetScopes = []): array
    {
        $cursor = $after === null ? '' : 'AND (x.occurred_at, x.timeline_id) < (CAST(? AS timestamptz), CAST(? AS uuid))';
        $bindings = [json_encode(array_map(static fn ($target): array => [
            'entity_type' => $target->type, 'entity_id' => $target->id,
            'allowed_scopes' => array_column($targetScopes[$target->type.':'.$target->id] ?? $scopes, 'value'),
        ], $targets), JSON_THROW_ON_ERROR), $company, $actor];
        if ($after !== null) {
            array_push($bindings, $after->timestamp(), $after->id);
        }
        $rows = $db->select(<<<SQL
            WITH top_entries AS (
                SELECT DISTINCT hit.occurred_at, hit.timeline_id
                FROM pg_catalog.jsonb_to_recordset(CAST(? AS jsonb)) AS refs(entity_type text, entity_id uuid, allowed_scopes text[])
                CROSS JOIN LATERAL (
                    SELECT x.occurred_at, x.timeline_id FROM crm.crm_timeline_targets x
                    JOIN crm.crm_timeline t ON t.company_id = x.company_id AND t.occurred_at = x.occurred_at
                        AND t.id = x.timeline_id AND t.hidden_at IS NULL
                    WHERE x.company_id = ? AND x.entity_type = refs.entity_type AND x.entity_id = refs.entity_id
                      AND x.is_hidden = false AND x.visibility_scope = ANY (refs.allowed_scopes)
                      AND (x.visibility_scope <> 'private_author' OR x.author_id = ?)
                      AND (t.visibility_scope, t.author_id) IS NOT DISTINCT FROM (x.visibility_scope, x.author_id)
                      $cursor
                    ORDER BY x.occurred_at DESC, x.timeline_id DESC LIMIT 51
                ) AS hit
                ORDER BY hit.occurred_at DESC, hit.timeline_id DESC LIMIT 51
            )
            SELECT t.id, t.occurred_at, t.entry_type, t.visibility_scope, t.author_id,
                t.title, t.body, t.payload, t.is_editable, t.edited_at
            FROM top_entries p JOIN crm.crm_timeline t ON t.id = p.timeline_id AND t.occurred_at = p.occurred_at
            WHERE t.company_id = ?
            ORDER BY p.occurred_at DESC, p.timeline_id DESC
            SQL, [...$bindings, $company], false);

        return array_map(static function (object $row): array {
            $entry = (array) $row;
            $entry['payload'] = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);

            return $entry;
        }, $rows);
    }
}
