<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use App\Operations\OperationReceiptStore;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
use FlexCrm\Modules\Calendar\Application\Dtos\ManagePersonalReminderInput;
use FlexCrm\Modules\Calendar\Application\Services\CalendarWakeupScheduler;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Persistence and idempotency repository for `calendar.personal_reminders`.
 *
 * All mutations run inside a tenant-scoped transaction under `crm_core_runtime`,
 * coupling the reminder row and its `cal.reminder.fire` wakeup atomically.
 */
final readonly class ManagePersonalReminderRepository
{
    public function __construct(
        private CalendarWakeupScheduler $wakeups,
        private CalendarAclResolver $acl,
        private RecurrenceEngine $recurrence,
        private ?OperationReceiptStore $receipts = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
        private ?StateMachineSqlGuard $stateGuard = null,
    ) {}

    /** @return array<string, mixed>|null */
    public function fence(
        ConnectionInterface $db,
        string $operation,
        string $idempotencyKey,
        array $digestPayload,
        string $principalId,
    ): ?array {
        $digest = $this->digest($digestPayload);
        try {
            if ($this->receipts !== null) {
                return $this->receipts->fence($db, $operation, $idempotencyKey, $digest, $principalId)?->payload;
            }
            $row = $db->selectOne(
                "SELECT * FROM integration.fence_operation_v1(?, ?, decode(?, 'hex'), ?::uuid)",
                [$operation, $idempotencyKey, substr($digest, strlen(JcsDigest::PREFIX)), $principalId],
                false,
            );

            return match ($row?->outcome) {
                'fresh' => null,
                'busy' => throw CalendarProblems::fromCode('command_in_progress', 409, 'Retry the personal reminder operation.'),
                'mismatch' => throw CalendarProblems::fromCode('idempotency_conflict', 409, 'This idempotency key belongs to a different request.'),
                'replay' => json_decode((string) $row->body, true, flags: JSON_THROW_ON_ERROR),
                default => null,
            };
        } catch (DomainProblem $error) {
            throw match ($error->errorCode) {
                'protocol.idempotency_payload_mismatch' => CalendarProblems::fromCode('idempotency_conflict', 409, 'This idempotency key belongs to a different request.'),
                'protocol.command_in_progress' => CalendarProblems::fromCode('command_in_progress', 409, 'Retry the personal reminder operation.'),
                default => $error,
            };
        }
    }

    /** @param array<string, mixed> $body */
    public function storeReceipt(
        ConnectionInterface $db,
        string $operation,
        string $idempotencyKey,
        array $digestPayload,
        string $principalId,
        int $status,
        array $body,
    ): void {
        $digest = $this->digest($digestPayload);
        if ($this->receipts !== null) {
            $this->receipts->store(
                $db,
                $operation,
                $idempotencyKey,
                $digest,
                $principalId,
                new OperationResultEnvelope($status, $body),
            );

            return;
        }
        $db->selectOne(
            "SELECT integration.store_operation_v1(?, ?, decode(?, 'hex'), ?::uuid, ?::smallint, ?::jsonb)",
            [
                $operation,
                $idempotencyKey,
                substr($digest, strlen(JcsDigest::PREFIX)),
                $principalId,
                $status,
                json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ],
            false,
        );
    }

    /** @return array<string, mixed> */
    public function create(
        Connection $db,
        string $companyId,
        string $ownerId,
        ManagePersonalReminderInput $input,
        DateTimeImmutable $fireAtUtc,
    ): array {
        $id = UuidV7::generate();
        $operationId = UuidV7::generate();
        $wakeupId = $this->wakeups->personalReminder($db, $companyId, $id, $ownerId, 1, $fireAtUtc);

        $row = $db->selectOne(<<<'SQL'
            INSERT INTO calendar.personal_reminders (
                company_id, id, owner_id, source_type, source_id, occurrence_key,
                offset_minutes, fire_at, tzid, state, wakeup_id, operation_id, version
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?::timestamptz,
                ?, ?::timestamptz, ?, 'scheduled', ?::uuid, ?::uuid, 1
            )
            RETURNING id, owner_id, source_type, source_id, occurrence_key, offset_minutes,
                      fire_at, tzid, state, fired_at, cancelled_at, wakeup_id, version
            SQL, [
                $companyId,
                $id,
                $ownerId,
                $input->sourceType,
                $input->sourceId,
                $input->occurrenceKey,
                $input->offsetMinutes,
                $fireAtUtc->format(DATE_ATOM),
                $input->tzid,
                $wakeupId,
                $operationId,
            ], false);

        return self::formatRow($row);
    }

    public function lockForOwner(Connection $db, string $companyId, string $ownerId, string $id): object
    {
        $row = $db->selectOne(<<<'SQL'
            SELECT id, owner_id, source_type, source_id, occurrence_key, offset_minutes,
                   fire_at, tzid, state, fired_at, cancelled_at, wakeup_id, version
            FROM calendar.personal_reminders
            WHERE company_id = ?::uuid AND id = ?::uuid AND owner_id = ?::uuid
            FOR UPDATE NOWAIT
            SQL, [$companyId, $id, $ownerId], false);

        if ($row === null) {
            throw CalendarProblems::missing('Personal reminder was not found.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    public function updateLocked(
        Connection $db,
        string $companyId,
        string $ownerId,
        object $current,
        string $tzid,
        ?int $offsetMinutes,
        DateTimeImmutable $newFireAtUtc,
    ): array {
        $oldVersion = (int) $current->version;
        $nextVersion = $oldVersion + 1;
        $this->wakeups->cancelPersonalReminder($db, $companyId, (string) $current->id, $oldVersion);
        $newWakeupId = $this->wakeups->personalReminder($db, $companyId, (string) $current->id, $ownerId, $nextVersion, $newFireAtUtc);

        $row = $db->selectOne(<<<'SQL'
            UPDATE calendar.personal_reminders
               SET offset_minutes = ?,
                   fire_at = ?::timestamptz,
                   tzid = ?,
                   wakeup_id = ?::uuid,
                   version = version + 1,
                   updated_at = pg_catalog.clock_timestamp()
             WHERE company_id = ?::uuid
               AND id = ?::uuid
               AND owner_id = ?::uuid
               AND version = ?
               AND state = 'scheduled'
            RETURNING id, owner_id, source_type, source_id, occurrence_key, offset_minutes,
                      fire_at, tzid, state, fired_at, cancelled_at, wakeup_id, version
            SQL, [
                $offsetMinutes,
                $newFireAtUtc->format(DATE_ATOM),
                $tzid,
                $newWakeupId,
                $companyId,
                (string) $current->id,
                $ownerId,
                $oldVersion,
            ], false);

        if ($row === null) {
            throw CalendarProblems::fromCode('version_conflict', 409, 'Personal reminder version conflict.');
        }

        return self::formatRow($row);
    }

    public function cancelLocked(Connection $db, string $companyId, string $ownerId, object $current): void
    {
        $oldVersion = (int) $current->version;
        $this->wakeups->cancelPersonalReminder($db, $companyId, (string) $current->id, $oldVersion);

        $cancelSql = static fn (): int => $db->affectingStatement(<<<'SQL'
            UPDATE calendar.personal_reminders
               SET state = 'cancelled',
                   cancelled_at = pg_catalog.clock_timestamp(),
                   wakeup_id = NULL,
                   version = version + 1,
                   updated_at = pg_catalog.clock_timestamp()
             WHERE company_id = ?::uuid
               AND id = ?::uuid
               AND owner_id = ?::uuid
               AND version = ?
               AND state = 'scheduled'
            SQL, [$companyId, (string) $current->id, $ownerId, $oldVersion]);
        $affected = $this->stateGuard !== null
            ? $this->stateGuard->runGuarded('calendar.personal_reminder', ['calendar.personal_reminders'], $cancelSql, $db)
            : $cancelSql();

        if ($affected !== 1) {
            throw CalendarProblems::fromCode('version_conflict', 409, 'Personal reminder version conflict.');
        }
    }

    /**
     * Recalculate ONLY relative (`offset_minutes IS NOT NULL`) scheduled reminders for a source
     * across ALL owners inside the company.
     * Absolute reminders (`offset_minutes IS NULL`) are never shifted.
     * Overdue recalculated reminders (`newFireAt <= now`) are cancelled without implicit delivery.
     */
    public function recalculateRelativeForSource(
        Connection $db,
        string $companyId,
        string $sourceType,
        string $sourceId,
        ?DateTimeImmutable $occurrenceKey = null,
        ?DateTimeImmutable $newTargetUtc = null,
        bool $cancelled = false,
        bool $includeFromOccurrence = false,
        ?int $deltaSeconds = null,
        ?string $rebindSourceId = null,
    ): int {
        $utc = new DateTimeZone('UTC');
        $occKeyParam = $occurrenceKey?->setTimezone($utc)->format(DATE_ATOM);

        $rows = $db->select(
            'SELECT id, owner_id, offset_minutes, version, occurrence_key
               FROM calendar.lock_relative_reminders_for_source_v1(?::uuid, ?, ?::uuid, ?::timestamptz, ?::boolean)',
            [$companyId, $sourceType, $sourceId, $occKeyParam, $includeFromOccurrence],
            false,
        );
        if ($rows === []) {
            return 0;
        }

        $now = new DateTimeImmutable();
        $updated = 0;
        foreach ($rows as $row) {
            $rowId = (string) $row->id;
            $rowOwnerId = (string) $row->owner_id;
            $oldVersion = (int) $row->version;
            $this->wakeups->cancelPersonalReminder($db, $companyId, $rowId, $oldVersion);

            $newOccurrenceKeyUtc = null;
            $effectiveTargetUtc = null;
            if (!$cancelled) {
                if ($row->occurrence_key !== null) {
                    $oldOccUtc = (new DateTimeImmutable((string) $row->occurrence_key))->setTimezone($utc);
                    if ($deltaSeconds !== null) {
                        $shiftedOccUtc = $oldOccUtc->setTimestamp($oldOccUtc->getTimestamp() + $deltaSeconds);
                        $newOccurrenceKeyUtc = $shiftedOccUtc;
                        $effectiveTargetUtc = $shiftedOccUtc;
                    } elseif ($newTargetUtc !== null) {
                        $effectiveTargetUtc = $newTargetUtc->setTimezone($utc);
                    } elseif ($rebindSourceId !== null) {
                        $effectiveTargetUtc = $oldOccUtc;
                    }
                } elseif ($newTargetUtc !== null) {
                    $effectiveTargetUtc = $newTargetUtc->setTimezone($utc);
                }
            }

            $newFireAt = null;
            if (!$cancelled && $effectiveTargetUtc !== null) {
                $candidate = $effectiveTargetUtc->setTimestamp(
                    $effectiveTargetUtc->getTimestamp() - ((int) $row->offset_minutes) * 60,
                );
                if ($candidate > $now) {
                    $newFireAt = $candidate;
                }
            }

            if ($newFireAt === null) {
                // Source/occurrence cancelled or recalculated time is already overdue: cancel without implicit firing.
                $db->scalar(
                    'SELECT calendar.apply_relative_reminder_recalc_v1(?::uuid, ?::uuid, ?::bigint, NULL::uuid, NULL::timestamptz, NULL::timestamptz, NULL::uuid)',
                    [$companyId, $rowId, $oldVersion],
                    false,
                );
            } else {
                $nextVersion = $oldVersion + 1;
                $wakeupId = $this->wakeups->personalReminder($db, $companyId, $rowId, $rowOwnerId, $nextVersion, $newFireAt);
                $db->scalar(
                    'SELECT calendar.apply_relative_reminder_recalc_v1(?::uuid, ?::uuid, ?::bigint, ?::uuid, ?::timestamptz, ?::timestamptz, ?::uuid)',
                    [
                        $companyId,
                        $rowId,
                        $oldVersion,
                        $rebindSourceId,
                        $newOccurrenceKeyUtc?->format(DATE_ATOM),
                        $newFireAt->format(DATE_ATOM),
                        $wakeupId,
                    ],
                    false,
                );
            }
            ++$updated;
        }

        return $updated;
    }

    /**
     * Resolve and authorize a source target inside the active company.
     * Throws 404 when the target does not exist, belongs to another company, is cancelled/deleted,
     * or the caller lacks visibility to the source.
     *
     * @return array{targetUtc: ?DateTimeImmutable, title: ?string}
     */
    public function resolveSourceTarget(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $sourceType,
        string $sourceId,
        ?string $occurrenceKey,
        bool $canReadTask,
        bool $canReadEvent,
        bool $canReadDeal,
        ?string $taskDataScope = null,
    ): array {
        return match ($sourceType) {
            'task' => $this->resolveTaskSource($db, $companyId, $actorId, $sourceId, $canReadTask, $taskDataScope),
            'event' => $this->resolveEventSource($db, $companyId, $actorId, $sourceId, $occurrenceKey, $canReadEvent),
            'deal' => $this->resolveDealSource($db, $companyId, $sourceId, $canReadDeal),
            default => throw CalendarProblems::invalid('Unsupported reminder source type.'),
        };
    }

    /**
     * Best-effort source title lookup for `calendar.reminders.list`.
     * Returns `null` whenever access was revoked or the source is no longer accessible.
     */
    public function resolveVisibleSourceTitle(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        ?string $sourceType,
        ?string $sourceId,
        ?string $occurrenceKey,
        bool $canReadTask,
        bool $canReadEvent,
        bool $canReadDeal,
        ?string $taskDataScope = null,
    ): ?string {
        if ($sourceType === null || $sourceId === null) {
            return null;
        }
        try {
            $resolved = $this->resolveSourceTarget(
                db: $db,
                companyId: $companyId,
                actorId: $actorId,
                sourceType: $sourceType,
                sourceId: $sourceId,
                occurrenceKey: $occurrenceKey,
                canReadTask: $canReadTask,
                canReadEvent: $canReadEvent,
                canReadDeal: $canReadDeal,
                taskDataScope: $taskDataScope,
            );

            return $resolved['title'];
        } catch (DomainProblem) {
            return null;
        }
    }

    /**
     * @param array{fireAt: string, id: string}|null $cursor
     * @return array{rows: list<object>, hasMore: bool}
     */
    public function listWindow(
        ConnectionInterface $db,
        string $companyId,
        string $ownerId,
        DateTimeImmutable $startUtc,
        DateTimeImmutable $endUtc,
        int $limit,
        ?array $cursor,
    ): array {
        $clampedLimit = max(1, min(200, $limit));
        $sql = <<<'SQL'
            SELECT id, owner_id, source_type, source_id, occurrence_key, offset_minutes,
                   fire_at, tzid, state, fired_at, cancelled_at, wakeup_id, version
              FROM calendar.personal_reminders
             WHERE company_id = ?::uuid
               AND owner_id = ?::uuid
               AND fire_at >= ?::timestamptz
               AND fire_at < ?::timestamptz
            SQL;
        $bindings = [
            $companyId,
            $ownerId,
            $startUtc->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            $endUtc->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
        ];

        if ($cursor !== null) {
            $sql .= ' AND (fire_at, id) > (?::timestamptz, ?::uuid)';
            $bindings[] = $cursor['fireAt'];
            $bindings[] = $cursor['id'];
        }

        $sql .= ' ORDER BY fire_at ASC, id ASC LIMIT ?';
        $bindings[] = $clampedLimit + 1;

        $rows = $db->select($sql, $bindings, false);
        $hasMore = count($rows) > $clampedLimit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $clampedLimit);
        }

        return ['rows' => $rows, 'hasMore' => $hasMore];
    }

    /** @return array<string, mixed> */
    public static function formatRow(object $row, ?string $sourceTitle = null, ?string $displayTzid = null): array
    {
        $tzid = (string) $row->tzid;
        $targetTz = new DateTimeZone($displayTzid ?? $tzid);
        $fireAt = (new DateTimeImmutable((string) $row->fire_at))->setTimezone($targetTz)->format(DATE_ATOM);

        $item = [
            'id' => (string) $row->id,
            'fireAt' => $fireAt,
            'tzid' => $tzid,
            'state' => (string) $row->state,
            'version' => (int) $row->version,
        ];

        if ($row->source_type !== null && $row->source_id !== null) {
            $source = [
                'type' => (string) $row->source_type,
                'id' => (string) $row->source_id,
            ];
            if ($row->occurrence_key !== null) {
                $source['occurrenceKey'] = (new DateTimeImmutable((string) $row->occurrence_key))
                    ->setTimezone($targetTz)
                    ->format(DATE_ATOM);
            }
            $item['source'] = $source;
        }

        if ($row->offset_minutes !== null) {
            $item['offsetMinutes'] = (int) $row->offset_minutes;
        }

        if ($sourceTitle !== null && $sourceTitle !== '') {
            $item['sourceTitle'] = $sourceTitle;
        }

        return $item;
    }

    /** @return array{targetUtc: ?DateTimeImmutable, title: ?string} */
    private function resolveTaskSource(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $taskId,
        bool $canReadTask,
        ?string $dataScope,
    ): array {
        if (!$canReadTask) {
            throw CalendarProblems::missing('Referenced task is unavailable.');
        }
        $table = TaskTable::Tasks->qualified($db);
        $row = $db->selectOne(
            "SELECT id, title, due_at, author_id, assignee_id, project_id
               FROM {$table}
              WHERE company_id = ?::uuid AND id = ?::uuid AND deleted_at IS NULL
              LIMIT 1",
            [$companyId, $taskId],
            false,
        );
        if ($row === null) {
            throw CalendarProblems::missing('Referenced task was not found.');
        }
        if ($dataScope === 'own' && (string) $row->author_id !== $actorId && (string) $row->assignee_id !== $actorId) {
            throw CalendarProblems::missing('Referenced task is unavailable.');
        }
        $dueAt = $row->due_at !== null ? (new DateTimeImmutable((string) $row->due_at))->setTimezone(new DateTimeZone('UTC')) : null;

        return ['targetUtc' => $dueAt, 'title' => is_string($row->title) ? $row->title : null];
    }

    /** @return array{targetUtc: ?DateTimeImmutable, title: ?string} */
    private function resolveEventSource(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        string $eventId,
        ?string $occurrenceKey,
        bool $canReadEvent,
    ): array {
        if (!$canReadEvent) {
            throw CalendarProblems::missing('Referenced event is unavailable.');
        }
        $hasV2 = (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.events') IS NOT NULL", [], false);
        $eventsTable = $hasV2 ? 'calendar.events' : 'office_ops.cal_events';
        $calendarsTable = $hasV2 ? 'calendar.calendars' : 'office_ops.cal_calendars';
        $sharesTable = $hasV2 ? 'calendar.calendar_shares' : 'office_ops.cal_calendar_shares';
        $overridesTable = $hasV2 ? 'calendar.event_overrides' : 'office_ops.cal_event_overrides';
        $attendeesTable = $hasV2 ? 'calendar.attendees' : 'office_ops.cal_attendees';

        $event = $db->selectOne(
            "SELECT id, company_id, calendar_id, title, visibility, status, timezone, dtstart_local, dtstart_utc, rrule
               FROM {$eventsTable}
              WHERE company_id = ?::uuid AND id = ?::uuid AND status <> 'cancelled'
              LIMIT 1",
            [$companyId, $eventId],
            false,
        );
        if ($event === null) {
            throw CalendarProblems::missing('Referenced event was not found.');
        }

        $cal = $db->selectOne(<<<SQL
            SELECT c.id, c.company_id, c.kind, c.owner_user_id, c.company_default_acl,
                   COALESCE((
                       SELECT MAX(s.access_rank)
                         FROM {$sharesTable} AS s
                        WHERE s.company_id = c.company_id
                          AND s.calendar_id = c.id
                          AND s.grantee_type = 'user'
                          AND s.grantee_id = ?::uuid
                   ), 0)::integer AS share_rank
              FROM {$calendarsTable} AS c
             WHERE c.company_id = ?::uuid AND c.id = ?::uuid
             LIMIT 1
            SQL, [$actorId, $companyId, (string) $event->calendar_id], false);
        $rank = $cal !== null ? $this->acl->rank($cal, $actorId, $companyId, (int) $cal->share_rank) : 0;
        $isAttendee = (bool) $db->scalar(
            "SELECT EXISTS (SELECT 1 FROM {$attendeesTable} WHERE company_id = ?::uuid AND event_id = ?::uuid AND user_id = ?::uuid AND attendee_type = 'user' AND override_id IS NULL)",
            [$companyId, $eventId, $actorId],
            false,
        );
        if ($rank < CalendarAclResolver::VIEW && !$isAttendee) {
            throw CalendarProblems::missing('Referenced event is unavailable.');
        }

        $isPrivate = in_array((string) $event->visibility, ['private', 'confidential'], true);
        $visibleTitle = ($isPrivate && $rank < CalendarAclResolver::EDIT && !$isAttendee)
            ? null
            : (is_string($event->title) ? $event->title : null);

        $targetUtc = $event->dtstart_utc !== null
            ? (new DateTimeImmutable((string) $event->dtstart_utc))->setTimezone(new DateTimeZone('UTC'))
            : null;

        if ($occurrenceKey !== null) {
            $occUtc = (new DateTimeImmutable($occurrenceKey))->setTimezone(new DateTimeZone('UTC'));
            $override = $db->selectOne(
                "SELECT override_kind, changes FROM {$overridesTable} WHERE company_id = ?::uuid AND event_id = ?::uuid AND recurrence_id_utc = ?::timestamptz LIMIT 1",
                [$companyId, $eventId, $occUtc->format(DATE_ATOM)],
                false,
            );
            if ($override !== null && $override->override_kind === 'cancelled') {
                throw CalendarProblems::missing('Referenced occurrence was cancelled.');
            }
            if ($event->rrule !== null && $event->dtstart_local !== null) {
                $matches = $this->recurrence->expand(
                    (string) $event->dtstart_local,
                    (string) $event->timezone,
                    (string) $event->rrule,
                    $occUtc,
                    $occUtc->modify('+1 second'),
                );
                if ($matches === []) {
                    throw CalendarProblems::missing('Referenced occurrence is no longer part of the event series.');
                }
            } elseif ($targetUtc === null || $targetUtc != $occUtc) {
                throw CalendarProblems::missing('Referenced occurrence does not match the event.');
            }

            if ($override !== null) {
                $changes = json_decode((string) $override->changes, true, 16, JSON_THROW_ON_ERROR);
                if (isset($changes['dtstart_local'])) {
                    $resolved = $this->recurrence->start(
                        (string) $changes['dtstart_local'],
                        (string) ($changes['timezone'] ?? $event->timezone),
                        isset($changes['utc_offset_minutes']) ? (int) $changes['utc_offset_minutes'] : null,
                    );
                    $targetUtc = $resolved['utc'];
                } else {
                    $targetUtc = $occUtc;
                }
                if (isset($changes['title']) && is_string($changes['title']) && $visibleTitle !== null) {
                    $visibleTitle = $changes['title'];
                }
            } else {
                $targetUtc = $occUtc;
            }
        }

        return ['targetUtc' => $targetUtc, 'title' => $visibleTitle];
    }

    /** @return array{targetUtc: ?DateTimeImmutable, title: ?string} */
    private function resolveDealSource(
        ConnectionInterface $db,
        string $companyId,
        string $dealId,
        bool $canReadDeal,
    ): array {
        if (!$canReadDeal) {
            throw CalendarProblems::missing('Referenced deal is unavailable.');
        }
        $hasV2 = (bool) $db->scalar("SELECT pg_catalog.to_regclass('sales.deals') IS NOT NULL", [], false);
        $table = $hasV2 ? 'sales.deals' : 'crm.crm_deals';
        $row = $db->selectOne(
            "SELECT id, title FROM {$table} WHERE company_id = ?::uuid AND id = ?::uuid AND deleted_at IS NULL LIMIT 1",
            [$companyId, $dealId],
            false,
        );
        if ($row === null) {
            throw CalendarProblems::missing('Referenced deal was not found.');
        }

        return ['targetUtc' => null, 'title' => is_string($row->title) ? $row->title : null];
    }

    /** @param array<string, mixed> $payload */
    private function digest(array $payload): string
    {
        return JcsDigest::ofCanonical($this->jcs->canonicalizeValue($payload))->value;
    }
}
