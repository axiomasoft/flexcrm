<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\InTransactionPort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Sales\Contracts\MeetingActivitySync;
use FlexCrm\Modules\Calendar\Contracts\MeetingPairSync;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Application\Actions\MaterializeOccurrencesAction;
use FlexCrm\Modules\Calendar\Application\Actions\RecordCalendarChangeAction;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;

use FlexCrm\Modules\Sales\Contracts\PairedCalendarEvent;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use LogicException;

final readonly class MeetingPairService implements PairedCalendarEvent
{
    public function __construct(private MeetingPairSync $pairs, private MeetingActivitySync $activities,
        private CalendarEventStore $events, private RecurrenceEngine $recurrence,
        private MaterializeOccurrencesAction $materialize, private RecordCalendarChangeAction $changes,
        private CalendarWakeupScheduler $wakeups) {}

    public function lockEvent(Connection $db, string $eventId): object
    {
        if ($db->transactionLevel() !== 1) {
            throw new LogicException('Meeting pairing requires a root tenant transaction.');
        }

        return $this->pairs->lock($db, $eventId);
    }

    #[InTransactionPort('Update a linked calendar event and CRM meeting atomically.')]
    public function sync(Connection $db, ScopeContext $scope, string $eventId, ?string $dealId): void
    {
        $event = $this->lockEvent($db, $eventId);
        $company = $scope->scopeId ?? throw CalendarProblems::denied();
        $actor = $scope->actorId ?? throw CalendarProblems::denied();
        if ($company !== $event->company_id) {
            throw CalendarProblems::fromCode('cross_company_pairing_forbidden', 422, 'The meeting belongs to a different company.');
        }
        $id = $this->activities->sync($db, $company, $actor, $event, $dealId, $dealId !== null);
        $this->pairs->link($db, $company, $eventId, $id);
    }

    public function lockForActivity(Connection $db, string $company, string $eventId, string $activityId): object
    {
        try {
            $event = $this->lockEvent($db, $eventId);
        } catch (DomainProblem) {
            throw self::pairChanged();
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) !== '55P03') {
                throw $error;
            }
            throw self::pairChanged();
        }
        if ($event->company_id !== $company || $event->paired_crm_activity_id !== $activityId) {
            throw self::pairChanged();
        }

        return $event;
    }

    public function applyActivityEdit(Connection $db, object $event, array $changes, bool $archive): array
    {
        $updates = [];
        if (($changes['activity_type'] ?? 'meeting') !== 'meeting' || isset($changes['email_meta'])) {
            throw CalendarProblems::invalid();
        }
        foreach (['subject' => 'title', 'description' => 'description'] as $source => $target) {
            if (array_key_exists($source, $changes)) {
                $updates[$target] = $changes[$source];
            }
        }
        if ($archive || ($changes['status'] ?? null) === 'canceled') {
            $updates['status'] = 'cancelled';
        } elseif (isset($changes['status']) && $event->status === 'cancelled') {
            $updates['status'] = 'confirmed';
        }
        if (array_key_exists('scheduled_at', $changes) || array_key_exists('due_at', $changes)) {
            if ((array_key_exists('scheduled_at', $changes) && $changes['scheduled_at'] === null)
                || (array_key_exists('due_at', $changes) && $changes['due_at'] === null)) {
                throw CalendarProblems::invalid();
            }
            $start = new DateTimeImmutable($changes['scheduled_at'] ?? $event->dtstart_utc);
            $end = isset($changes['due_at']) ? new DateTimeImmutable($changes['due_at'])
                : $start->setTimestamp($start->getTimestamp() + (int) $event->duration_seconds);
            $duration = $end->getTimestamp() - $start->getTimestamp();
            $local = $start->setTimezone(new DateTimeZone($event->timezone))->format('Y-m-d H:i:s');
            $resolved = $this->recurrence->start($local, $event->timezone);
            if ($duration < 1 || $duration > 31622400 || $resolved['utc'] != $start) {
                throw CalendarProblems::invalid();
            }
            $updates += ['dtstart_local' => $local, 'dtstart_utc' => $start->format(DATE_ATOM),
                'duration_seconds' => $duration, 'dst_adjusted' => false];
            $changes = array_replace($changes, ['scheduled_at' => $start->format(DATE_ATOM), 'due_at' => $end->format(DATE_ATOM),
                'duration_sec' => $duration]);
        }
        if ($updates !== []) {
            $updated = $this->events->save($db, $event->company_id, $event->id, $updates);
            $now = new DateTimeImmutable();
            $this->materialize->execute($db, $updated, $now, false);
            if ($updated->rrule !== null && $updated->status !== 'cancelled') {
                $this->wakeups->horizon($db, $updated->company_id, $updated->id, $now);
            }
            $kind = $updated->status === 'cancelled' ? 'deleted' : ($event->status === 'cancelled' ? 'added' : 'modified');
            $this->changes->execute($db, $updated, $kind);
        }

        return $changes;
    }

    private static function pairChanged(): DomainProblem
    {
        return CalendarProblems::fromCode('command_in_progress', 409, 'Retry the meeting command.', true);
    }
}
