<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Contracts\MeetingActivitySync;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\TimelineEntryDto;
use FlexCrm\Modules\Sales\Contracts\TimelineWriter;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

final readonly class PgMeetingActivityRepository implements MeetingActivitySync
{
    public function __construct(private TimelineWriter $timeline) {}

    public function dealFacts(Connection $db, string $id, bool $lock = false): ?array
    {
        $row = $db->table('crm.crm_deals as d')->useWritePdo()->where('d.id', $id)->whereNull('d.archived_at')
            ->leftJoin('crm.crm_stages as s', 's.id', '=', 'd.stage_id')
            ->when($lock, static fn (Builder $query) => $query->lock('FOR SHARE OF d NOWAIT'))
            ->first(['d.company_id', 'd.owner_id', 'd.owner_department_id as department_id', 'd.pipeline_id',
                'd.stage_id', $db->raw('coalesce(s.code, d.stage_id::text) as stage')]);

        return $row === null ? null : (array) $row;
    }

    public function linkedDeal(Connection $db, string $activity): ?string
    {
        return $db->table('crm.crm_activity_targets')->useWritePdo()->where([
            'activity_id' => $activity, 'entity_type' => 'deal', 'is_primary' => true,
        ])->value('entity_id');
    }

    public function sync(Connection $db, string $company, string $actor, object $event, ?string $deal, bool $allowDetails): string
    {
        $id = $event->paired_crm_activity_id ?? (string) Str::uuid7();
        $activities = $db->table('crm.crm_activities')->useWritePdo()->where(['company_id' => $company, 'id' => $id]);
        $activity = $event->paired_crm_activity_id !== null ? $activities->lock('FOR UPDATE NOWAIT')->first() : null;
        if ($event->paired_crm_activity_id !== null && ($activity === null || $activity->company_id !== $company
            || $activity->archived_at !== null || $activity->activity_type !== 'meeting' || $activity->calendar_event_id !== $event->id)) {
            throw $this->mismatch();
        }

        $target = $deal === null
            ? $db->table('crm.crm_activity_targets')->useWritePdo()->where(['company_id' => $company, 'activity_id' => $id,
                'entity_type' => 'deal', 'is_primary' => true])->value('entity_id')
            : $deal;
        $record = $target === null ? null : $db->table('crm.crm_deals')->useWritePdo()->where('id', $target)->first(['company_id']);
        if ($record === null || $record->company_id !== $company
            || ($activity !== null && $deal !== null && !$db->table('crm.crm_activity_targets')->useWritePdo()
                ->where(['company_id' => $company, 'activity_id' => $id, 'entity_type' => 'deal', 'entity_id' => $deal])->exists())) {
            throw $this->mismatch();
        }

        $start = new DateTimeImmutable($event->dtstart_utc);
        $end = $start->modify('+'.$event->duration_seconds.' seconds');
        $private = in_array($event->visibility, ['private', 'confidential'], true);
        $values = [
            'status' => $event->status === 'cancelled' ? 'canceled'
                : (in_array($activity?->status, ['done', 'missed'], true) ? $activity->status : 'planned'),
            'scheduled_at' => $start->format(DATE_ATOM), 'due_at' => $end->format(DATE_ATOM),
            'duration_sec' => $event->duration_seconds, 'is_private' => $private,
            'subject' => $allowDetails && !$private ? (mb_substr($event->title, 0, 255) ?: 'Meeting') : 'Meeting',
            'updated_at' => $db->raw('pg_catalog.clock_timestamp()'),
        ];
        if ($activity === null) {
            $db->table('crm.crm_activities')->insert($values + ['id' => $id, 'company_id' => $company, 'activity_type' => 'meeting',
                'owner_id' => $actor, 'direction' => 'out', 'calendar_event_id' => $event->id]);
            $db->table('crm.crm_activity_targets')->insert(['company_id' => $company, 'activity_id' => $id,
                'entity_type' => 'deal', 'entity_id' => $target, 'is_primary' => true]);
        } else {
            $activities->update($values);
        }

        $cursor = $this->timeline->append($db, new TimelineEntryDto(
            $company, new DateTimeImmutable(), 'activity.meeting',
            $private ? TimelineVisibility::PrivateAuthor : TimelineVisibility::Record,
            'calendar', [new TimelineTarget('deal', $target, true)], $actor,
            sourceRefType: 'activity', sourceRefId: $id, title: $values['subject'],
        ));
        if ($cursor->id === '') {
            throw SalesProblems::fromCode('command_in_progress', 409, 'Retry the meeting command.', true);
        }

        return $id;
    }

    private function mismatch(): DomainProblem
    {
        return SalesProblems::fromCode('cross_company_pairing_forbidden', 422, 'The meeting and CRM record must belong to the same company.');
    }
}
