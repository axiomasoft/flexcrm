<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Sales\Application\Activity\Ports\ActivityRepository;
use FlexCrm\Modules\Sales\Domain\Activity\ActivityInput;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final class PgActivityRepository implements ActivityRepository
{
    public function create(ConnectionInterface $db, string $company, string $owner, ?string $department, ActivityInput $activity): array
    {
        $row = $db->selectOne(<<<'SQL'
            INSERT INTO crm.crm_activities (
                company_id, activity_type, status, direction, subject, description, owner_id, owner_department_id,
                scheduled_at, due_at, completed_at, duration_sec, is_private, calendar_event_id, email_meta, call_meta
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), CAST(? AS jsonb))
            ON CONFLICT (company_id, (email_meta->>'message_id'))
                WHERE activity_type = 'email' AND email_meta->>'message_id' IS NOT NULL AND archived_at IS NULL
            DO NOTHING RETURNING id
            SQL, [
                $company, $activity->type, $activity->status, $activity->direction, $activity->subject, $activity->description,
                $owner, $department, $activity->scheduledAt?->format('Y-m-d\TH:i:s.uP'), $activity->dueAt?->format('Y-m-d\TH:i:s.uP'),
                $activity->completedAt?->format('Y-m-d\TH:i:s.uP'), $activity->durationSeconds, $activity->private,
                $activity->calendarEventId, $activity->emailMeta === null ? null : json_encode($activity->emailMeta, JSON_THROW_ON_ERROR),
                $activity->callMeta === null ? null : json_encode($activity->callMeta, JSON_THROW_ON_ERROR),
            ], false);
        if ($row === null) {
            $existing = $db->selectOne(<<<'SQL'
                SELECT id FROM crm.crm_activities
                WHERE company_id = ? AND activity_type = 'email' AND archived_at IS NULL AND email_meta->>'message_id' = ?
                SQL, [$company, $activity->emailMeta['message_id'] ?? null], false);

            return ['id' => $existing->id ?? throw new LogicException('Deduplicated email activity is unavailable.'), 'created' => false];
        }

        foreach ($activity->targets as $target) {
            $db->insert(<<<'SQL'
                INSERT INTO crm.crm_activity_targets (company_id, activity_id, entity_type, entity_id, is_primary)
                VALUES (?, ?, ?, ?, ?) ON CONFLICT DO NOTHING
                SQL, [$company, $row->id, $target->type, $target->id, $target->primary]);
        }

        return ['id' => $row->id, 'created' => true];
    }
}
