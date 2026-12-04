<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Application\Actions\BookResourceAction;
use FlexCrm\Modules\Calendar\Application\Actions\BookResourceInput;
use FlexCrm\Modules\Calendar\Application\Actions\CancelCalendarEventAction;
use FlexCrm\Modules\Calendar\Application\Actions\CancelCalendarEventInput;
use FlexCrm\Modules\Calendar\Application\Actions\RescheduleCalendarEventAction;
use FlexCrm\Modules\Calendar\Application\Actions\RescheduleCalendarEventInput;
use FlexCrm\Modules\Calendar\Application\Actions\ScheduleCalendarEventAction;
use FlexCrm\Modules\Calendar\Application\Actions\ScheduleCalendarEventInput;
use FlexCrm\Modules\Calendar\Application\Services\ValarmWakeupBridgeService;
use FlexCrm\Modules\Calendar\Domain\Contracts\EventRepository;
use FlexCrm\Modules\Calendar\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Calendar\Domain\Entities\CalendarEvent;
use FlexCrm\Modules\Calendar\Infrastructure\Outbox\CalendarOutboxPublisher;
use FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg\PgResourceBookingRepository;
use FlexCrm\Modules\Calendar\Presentation\Manifest\CalendarModuleManifest;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\ConnectionInterface;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once dirname(__DIR__).'/bootstrap.php';

final class CalendarGistBookingAndMcpTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-1000-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-1000-7000-8000-000000000002';
    private const string ACTOR_ID = '0194f3a0-1000-7000-8000-000000000003';

    public function test_schedule_event_publishes_outbox_meeting_changed_and_schedules_valarm_with_zero_tx_network_io(): void
    {
        $stored = [];
        $events = new class($stored) implements EventRepository {
            /** @param array<string, CalendarEvent> $stored */
            public function __construct(private array &$stored) {}

            public function findById(string $companyId, string $eventId, bool $forUpdate = false): ?CalendarEvent
            {
                return $this->stored[$eventId] ?? null;
            }

            public function listByRange(string $companyId, ?string $calendarId, DateTimeImmutable $fromUtc, DateTimeImmutable $untilUtc): array
            {
                return array_values($this->stored);
            }

            public function listBusyForCalendars(string $companyId, array $calendarIds, DateTimeImmutable $fromUtc, DateTimeImmutable $untilUtc): array
            {
                return array_values($this->stored);
            }

            public function create(CalendarEvent $event): CalendarEvent
            {
                $this->stored[$event->id] = $event;

                return $event;
            }

            public function updateWithOcc(CalendarEvent $event, int $expectedVersion): CalendarEvent
            {
                $this->stored[$event->id] = $event;

                return $event;
            }
        };

        $outboxEvents = [];
        $outbox = new CalendarOutboxPublisher(
            sink: static function (string $type, string $aggregateId, array $payload) use (&$outboxEvents): void {
                $outboxEvents[] = ['type' => $type, 'aggregate_id' => $aggregateId, 'payload' => $payload];
            },
        );

        $scheduledWakeups = [];
        $scheduler = new class($scheduledWakeups) implements WakeupScheduler {
            /** @param list<array<string, mixed>> $items */
            public function __construct(private array &$items) {}

            public function scheduleReminder(string $companyId, string $eventId, string $dedupeKey, DateTimeImmutable $dueAtUtc, int $offsetMinutes): string
            {
                $id = KernelUuidV7::generate();
                $this->items[] = ['id' => $id, 'event_id' => $eventId, 'offset' => $offsetMinutes, 'dedupe' => $dedupeKey];

                return $id;
            }

            public function cancelRemindersForEvent(string $companyId, string $eventId): void {}
        };

        $action = new ScheduleCalendarEventAction(
            events: $events,
            meetingPair: $outbox,
            valarms: new ValarmWakeupBridgeService($scheduler),
            outbox: $outbox,
        );

        $out = $action->execute(
            new ScheduleCalendarEventInput(
                calendarId: '0194f3a0-1000-7000-8000-000000000010',
                title: 'Deal Review',
                startsAtIso8601: '2026-06-15T10:00:00Z',
                endsAtIso8601: '2026-06-15T11:00:00Z',
                subjectRef: 'sales.deal:0194f3a0-1000-7000-8000-000000000099',
                valarmOffsetMinutes: [15, 60],
            ),
            $this->makeContext(),
        );

        self::assertSame(2, $out->scheduledRemindersCount);
        self::assertCount(2, $scheduledWakeups);
        self::assertCount(2, $outboxEvents);
        self::assertSame('CalendarMeetingChanged', $outboxEvents[0]['type']);
        self::assertSame('sales.deal:0194f3a0-1000-7000-8000-000000000099', $outboxEvents[0]['payload']['subject_ref']);
        self::assertSame('calendar.event.scheduled.v1', $outboxEvents[1]['type']);
    }

    public function test_overlapping_confirmed_resource_booking_maps_pg_gist_23p01_to_409_slot_conflict(): void
    {
        $insertedSlots = [];
        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('statement')->willReturnCallback(
            static function (string $sql, array $bindings = []) use (&$insertedSlots): bool {
                if (str_contains($sql, 'INSERT INTO calendar.resource_bookings')) {
                    $resourceId = (string) $bindings[2];
                    $slotLiteral = (string) $bindings[5];
                    [$startStr, $endStr] = explode(',', trim($slotLiteral, '[]()'));
                    $start = new DateTimeImmutable($startStr);
                    $end = new DateTimeImmutable($endStr);

                    foreach ($insertedSlots[$resourceId] ?? [] as [$existingStart, $existingEnd]) {
                        if ($start < $existingEnd && $existingStart < $end) {
                            $pdoEx = new PDOException('SQLSTATE[23P01]: Exclusion violation: ex_calendar_resource_no_overlap');
                            $pdoEx->errorInfo = ['23P01', 7, 'conflicting key value violates exclusion constraint'];
                            throw $pdoEx;
                        }
                    }

                    $insertedSlots[$resourceId][] = [$start, $end];
                }

                return true;
            },
        );

        $repo = new PgResourceBookingRepository($conn);
        $bookAction = new BookResourceAction($repo);
        $resourceId = '0194f3a0-1000-7000-8000-000000000050';

        $first = $bookAction->execute(
            new BookResourceInput(
                resourceId: $resourceId,
                eventId: '0194f3a0-1000-7000-8000-000000000061',
                startsAtIso8601: '2026-07-01T10:00:00Z',
                endsAtIso8601: '2026-07-01T11:00:00Z',
            ),
            $this->makeContext(),
        );
        self::assertSame('confirmed', $first->status);

        try {
            $ignored = $bookAction->execute(
                new BookResourceInput(
                    resourceId: $resourceId,
                    eventId: '0194f3a0-1000-7000-8000-000000000062',
                    startsAtIso8601: '2026-07-01T10:30:00Z',
                    endsAtIso8601: '2026-07-01T11:30:00Z',
                ),
                $this->makeContext(),
            );
            unset($ignored);
            self::fail('Expected overlapping resource booking to raise 409 calendar.slot_conflict.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('calendar.slot_conflict', $problem->errorCode);
        }
    }

    public function test_cancel_without_hitl_fails_closed_and_occ_reschedule_conflict_and_13_mcp_tools(): void
    {
        $eventId = '0194f3a0-1000-7000-8000-000000000077';
        $storedEvent = new CalendarEvent(
            id: $eventId,
            companyId: self::COMPANY_ID,
            calendarId: '0194f3a0-1000-7000-8000-000000000010',
            icalUid: $eventId.'@flexcrm.local',
            title: 'Sprint Sync',
            description: null,
            startsAtUtc: new DateTimeImmutable('2026-07-02T09:00:00Z'),
            endsAtUtc: new DateTimeImmutable('2026-07-02T10:00:00Z'),
            version: 3,
        );

        $repo = $this->createStub(EventRepository::class);
        $repo->method('findById')->willReturn($storedEvent);
        $outbox = new CalendarOutboxPublisher();

        // Missing at1: confirmation ticket on CancelCalendarEventAction => 428
        $cancelAction = new CancelCalendarEventAction($repo, $outbox);
        try {
            $ignored = $cancelAction->execute(new CancelCalendarEventInput($eventId, 3), $this->makeContext());
            unset($ignored);
            self::fail('Expected CancelCalendarEventAction without at1: to fail with 428.');
        } catch (DomainProblem $problem) {
            self::assertSame(428, $problem->httpStatus());
            self::assertSame('calendar.confirmation_required', $problem->errorCode);
        }

        // Stale OCC version on RescheduleCalendarEventAction => 409
        $rescheduleAction = new RescheduleCalendarEventAction($repo, $outbox);
        try {
            $ignored = $rescheduleAction->execute(
                new RescheduleCalendarEventInput($eventId, 2, '2026-07-02T11:00:00Z', '2026-07-02T12:00:00Z'),
                $this->makeContext(),
            );
            unset($ignored);
            self::fail('Expected stale OCC version to return 409.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('calendar.version_conflict', $problem->errorCode);
        }

        // Valid OCC reschedule consumes ValarmWakeupBridgeService::scheduleAlarmsForEvent() NoDiscard return
        $rescheduleRepo = new class($storedEvent) implements EventRepository {
            public function __construct(private CalendarEvent $stored) {}

            public function findById(string $companyId, string $eventId, bool $forUpdate = false): ?CalendarEvent
            {
                return $this->stored;
            }

            public function listByRange(string $companyId, ?string $calendarId, DateTimeImmutable $fromUtc, DateTimeImmutable $untilUtc): array
            {
                return [$this->stored];
            }

            public function listBusyForCalendars(string $companyId, array $calendarIds, DateTimeImmutable $fromUtc, DateTimeImmutable $untilUtc): array
            {
                return [$this->stored];
            }

            public function create(CalendarEvent $event): CalendarEvent
            {
                return $event;
            }

            public function updateWithOcc(CalendarEvent $event, int $expectedVersion): CalendarEvent
            {
                $this->stored = new CalendarEvent(
                    id: $event->id,
                    companyId: $event->companyId,
                    calendarId: $event->calendarId,
                    icalUid: $event->icalUid,
                    title: $event->title,
                    description: $event->description,
                    startsAtUtc: $event->startsAtUtc,
                    endsAtUtc: $event->endsAtUtc,
                    timezone: $event->timezone,
                    status: $event->status,
                    transparency: $event->transparency,
                    visibility: $event->visibility,
                    rrule: $event->rrule,
                    icalSequence: $event->icalSequence,
                    originMutationHash: $event->originMutationHash,
                    subjectRef: $event->subjectRef,
                    attendees: $event->attendees,
                    valarmOffsetMinutes: $event->valarmOffsetMinutes,
                    version: $expectedVersion + 1,
                );

                return $this->stored;
            }
        };
        $rescheduleOutboxEvents = [];
        $rescheduleOutbox = new CalendarOutboxPublisher(
            sink: static function (string $type, string $aggregateId, array $payload) use (&$rescheduleOutboxEvents): void {
                $rescheduleOutboxEvents[] = ['type' => $type, 'aggregate_id' => $aggregateId, 'payload' => $payload];
            },
        );
        $wakeupStub = new class implements WakeupScheduler {
            public function scheduleReminder(string $companyId, string $eventId, string $dedupeKey, DateTimeImmutable $dueAtUtc, int $offsetMinutes): string
            {
                return KernelUuidV7::generate();
            }

            public function cancelRemindersForEvent(string $companyId, string $eventId): void {}
        };
        $rescheduled = (new RescheduleCalendarEventAction(
            events: $rescheduleRepo,
            meetingPair: $rescheduleOutbox,
            valarms: new ValarmWakeupBridgeService($wakeupStub),
            outbox: $rescheduleOutbox,
        ))->execute(
            new RescheduleCalendarEventInput($eventId, 3, '2026-07-02T11:00:00Z', '2026-07-02T12:00:00Z'),
            $this->makeContext(),
        );
        self::assertSame(4, $rescheduled->version);
        self::assertCount(1, $rescheduleOutboxEvents);

        // Manifest exposes strictly 13 valid calendar_* MCP tools
        $manifest = new CalendarModuleManifest();
        $mcpNames = [];
        foreach ($manifest->operationClasses() as $opClass) {
            $attrs = (new ReflectionClass($opClass))->getAttributes(ExposeMcp::class);
            if ($attrs !== []) {
                /** @var ExposeMcp $mcp */
                $mcp = $attrs[0]->newInstance();
                $mcpNames[] = $mcp->name;
                self::assertMatchesRegularExpression('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $mcp->name);
                self::assertStringStartsWith('calendar_', $mcp->name);
            }
        }
        self::assertCount(13, $mcpNames);
    }

    private function makeContext(?string $idempotencyKey = null): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString(KernelUuidV7::generate()),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }
}
