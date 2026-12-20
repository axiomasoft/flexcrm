<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Calendar\Application\Actions\MaterializeOccurrencesAction;
use FlexCrm\Modules\Calendar\Application\Services\CalendarWakeupScheduler;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarSyncStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarWakeupStore;
use FlexCrm\Modules\Calendar\Contracts\PublicBookingStore;
use FlexCrm\Modules\Calendar\Contracts\ResourceBooking;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories\PgCalendarWakeupRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandler;
use FlexCrm\Modules\Tasks\Contracts\WakeupOutcome;
use FlexCrm\Modules\Tasks\Contracts\WakeupTypeRegistry;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

final readonly class CalendarWakeupHandlers implements WakeupHandler
{
    public function __construct(private WakeupTypeRegistry $kind, private CalendarEventStore $events,
        private CalendarSyncStore $sync, private ResourceBooking $resources, private PublicBookingStore $public,
        private CalendarWakeupStore $reminders, private MaterializeOccurrencesAction $materialize,
        private CalendarWakeupScheduler $scheduler,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true)) {}

    public static function kinds(): array
    {
        return [WakeupTypeRegistry::CalendarHorizon, WakeupTypeRegistry::CalendarReminder,
            WakeupTypeRegistry::CalendarResourceHold, WakeupTypeRegistry::CalendarBookingHold, WakeupTypeRegistry::CalendarSecretRotationAudit];
    }

    public function type(): WakeupTypeRegistry
    {
        return $this->kind;
    }

    public function handle(ConnectionInterface $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome
    {
        if (!$db instanceof Connection || $scope->scopeId !== $lease->companyId || $this->kind !== $lease->wakeup->type) {
            return WakeupOutcome::DeadLetter;
        }
        $id = $lease->wakeup->entityId;
        $now = new DateTimeImmutable();

        return match ($this->kind) {
            WakeupTypeRegistry::CalendarHorizon => $this->horizon($db, $lease->companyId, $id, $now),
            WakeupTypeRegistry::CalendarReminder => $this->remind($db, $scope, $lease),
            WakeupTypeRegistry::CalendarResourceHold => $this->resources->expire($db, $lease->companyId, $id)
                ? WakeupOutcome::Done : WakeupOutcome::Obsolete,
            WakeupTypeRegistry::CalendarBookingHold => $this->public->expire($db, $lease->companyId, $id)
                ? WakeupOutcome::Done : WakeupOutcome::Obsolete,
            WakeupTypeRegistry::CalendarSecretRotationAudit => $this->rotate($db, $scope, $lease, $now),
            default => WakeupOutcome::DeadLetter,
        };
    }

    private function horizon(Connection $db, string $company, string $id, DateTimeImmutable $now): WakeupOutcome
    {
        try {
            $event = $this->events->event($db, $id, true);
        } catch (DomainProblem $error) {
            if ($error->httpStatus() !== 404) {
                throw $error;
            }

            return WakeupOutcome::Obsolete;
        }
        if ($event->company_id !== $company || $event->rrule === null || $event->status === 'cancelled') {
            return WakeupOutcome::Obsolete;
        }
        $this->materialize->execute($db, $event, $now, true);
        $this->scheduler->horizon($db, $company, $id, $now);

        return WakeupOutcome::Done;
    }

    private function rotate(Connection $db, ScopeContext $scope, WakeupContext $lease, DateTimeImmutable $now): WakeupOutcome
    {
        $id = $lease->wakeup->entityId;
        $row = $this->sync->rotation($db, $lease->companyId, $id, $now);
        if ($row === null) {
            return WakeupOutcome::Obsolete;
        }
        if ($row->next_status !== $row->rotation_status && $row->next_status === 'overdue_alert') {
            $this->publish($db, $scope, $lease, 'cal.sync.failed', 'events_audit', [
                'connection_id' => $id, 'severity' => 'critical', 'reason' => 'secret_rotation_overdue',
                'after_diff' => ['rotation_status' => 'overdue_alert', 'severity' => 'critical'],
            ]);
        }

        return WakeupOutcome::Done;
    }

    private function remind(Connection $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome
    {
        if ($lease->wakeup->entityType === 'cal.personal_reminder') {
            return $this->firePersonalReminder($db, $scope, $lease);
        }

        $reminder = $this->reminders->reminder($db, $lease->companyId, $lease->wakeup->entityId, $lease->wakeup->dueAt);
        if ($reminder === null) {
            return WakeupOutcome::Obsolete;
        }
        $this->publish($db, $scope, $lease, 'cal.reminder.fired', 'notifications', ['event_id' => $reminder->event_id, 'user_id' => $reminder->user_id]);

        return WakeupOutcome::Done;
    }

    private function firePersonalReminder(Connection $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome
    {
        $payload = (array) $lease->wakeup->payload;
        $ownerId = $payload['owner_id'] ?? null;
        $version = $payload['version'] ?? null;
        if (!is_string($ownerId)
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $ownerId) !== 1
            || !is_int($version)
            || $version < 1
            || !ctype_digit($lease->leaseToken)
            || (int) $lease->leaseToken < 1) {
            return WakeupOutcome::Obsolete;
        }

        $ownerId = strtolower($ownerId);
        $leaseToken = (int) $lease->leaseToken;
        if ($this->reminders instanceof PgCalendarWakeupRepository) {
            if (!$this->reminders->isPersonalReminderRecipientEligible($db, $lease->companyId, $ownerId)) {
                return WakeupOutcome::Obsolete;
            }
            $fired = $this->reminders->firePersonalReminder(
                $db,
                $lease->companyId,
                $lease->wakeup->entityId,
                $ownerId,
                $version,
                $lease->id,
                $lease->workerId,
                $leaseToken,
            );
        } else {
            $eligibleRaw = $db->scalar(
                'SELECT calendar.personal_reminder_recipient_eligible_v1(?::uuid, ?::uuid)',
                [$lease->companyId, $ownerId],
                false,
            );
            $eligible = $eligibleRaw === true || $eligibleRaw === 1 || $eligibleRaw === 't' || $eligibleRaw === '1';
            if (!$eligible) {
                return WakeupOutcome::Obsolete;
            }
            $raw = $db->scalar(
                'SELECT calendar.fire_personal_reminder_v1(?::uuid, ?::uuid, ?::uuid, ?::bigint, ?::uuid, ?, ?::bigint)',
                [$lease->companyId, $lease->wakeup->entityId, $ownerId, $version, $lease->id, $lease->workerId, $leaseToken],
                false,
            );
            $fired = $raw === true || $raw === 1 || $raw === 't' || $raw === '1';
        }

        if (!$fired) {
            return WakeupOutcome::Obsolete;
        }

        $this->publish($db, $scope, $lease, 'cal.reminder.fired', 'notifications', [
            'reminder_id' => $lease->wakeup->entityId,
            'user_id' => $ownerId,
            'entity_type' => 'cal.personal_reminder',
            'version' => $version,
        ]);

        return WakeupOutcome::Done;
    }

    private function publish(Connection $db, ScopeContext $scope, WakeupContext $lease, string $type, string $consumer, array $payload): void
    {
        $envelope = $this->outbox->buildEnvelope(
            $lease->id, $type, 'crm', 'intra_account', $scope->accountId, $lease->companyId, 'company', $lease->companyId,
            'system', null, null, $type.':'.$lease->id, 1, 1, null, ['company_id' => $lease->companyId] + $payload,
        );
        if ($this->outbox->write($db, $envelope, [$consumer])->eventId !== $envelope->eventId) {
            throw new \LogicException('Calendar outbox receipt does not match the wakeup.');
        }
    }
}
