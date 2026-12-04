<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Attendance\Application\Actions\AssignWorkScheduleAction;
use FlexCrm\Modules\Attendance\Application\Actions\AssignWorkScheduleInput;
use FlexCrm\Modules\Attendance\Application\Actions\LockAndExportT13Action;
use FlexCrm\Modules\Attendance\Application\Actions\LockAndExportT13Input;
use FlexCrm\Modules\Attendance\Application\Queries\GetEmployeeTimesheetInput;
use FlexCrm\Modules\Attendance\Application\Queries\GetEmployeeTimesheetQuery;
use FlexCrm\Modules\Attendance\Application\Queries\GetProductionCalendarInput;
use FlexCrm\Modules\Attendance\Application\Queries\GetProductionCalendarQuery;
use FlexCrm\Modules\Attendance\Application\Queries\PreviewT13SummaryInput;
use FlexCrm\Modules\Attendance\Application\Queries\PreviewT13SummaryQuery;
use FlexCrm\Modules\Attendance\Domain\Contracts\AbsenceRequestRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\DayOverrideRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\TimesheetRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\AbsenceRequest;
use FlexCrm\Modules\Attendance\Domain\Entities\TimesheetPeriod;
use FlexCrm\Modules\Attendance\Domain\Entities\TimesheetRow;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;
use FlexCrm\Modules\Attendance\Infrastructure\Calendar\CalendarModuleAdapter;
use FlexCrm\Modules\Attendance\Infrastructure\Files\WireT13VaulterExporter;
use FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg\PgScheduleAssignmentRepository;
use FlexCrm\Modules\Attendance\Presentation\Manifest\AttendanceModuleManifest;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\ConnectionInterface;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once dirname(__DIR__, 5).'/packages/testing/tests/bootstrap.php';

final class AttendanceGistFlsAndLegalHoldTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-1000-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-1000-7000-8000-000000000002';
    private const string ACTOR_ID = '0194f3a0-1000-7000-8000-000000000003';
    private const string EMPLOYEE_ID = '0194f3a0-1000-7000-8000-000000000044';

    public function test_preview_and_lock_and_export_t13_executes_wire_calls_strictly_outside_db_tx(): void
    {
        $txLevel = 0;
        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('transactionLevel')->willReturnCallback(static function () use (&$txLevel): int {
            return $txLevel;
        });
        $conn->method('transaction')->willReturnCallback(static function (Closure $cb) use (&$txLevel): mixed {
            ++$txLevel;
            try {
                return $cb();
            } finally {
                --$txLevel;
            }
        });

        $periodId = KernelUuidV7::generate();
        $period = new TimesheetPeriod(
            id: $periodId,
            companyId: self::COMPANY_ID,
            periodMonth: new DateTimeImmutable('2026-04-01', new DateTimeZone('UTC')),
            status: 'open',
        );
        $row = new TimesheetRow(
            id: KernelUuidV7::generate(),
            companyId: self::COMPANY_ID,
            periodId: $periodId,
            employeeMemberId: self::EMPLOYEE_ID,
            employeeFullName: 'Петров Пётр Петрович',
            employeePosition: 'Разработчик',
            personnelNumber: 'TN-0101',
            workedMinutes: WorkMinutes::zero(),
        );

        $tsRepo = $this->createStub(TimesheetRepository::class);
        $tsRepo->method('findOrCreatePeriod')->willReturn($period);
        $tsRepo->method('listRowsForPeriod')->willReturn([$row]);
        $tsRepo->method('lockPeriod')->willReturn(new TimesheetPeriod(
            id: $periodId,
            companyId: self::COMPANY_ID,
            periodMonth: $period->periodMonth,
            status: 'locked',
            lockedAt: new DateTimeImmutable('2026-05-01T00:00:00Z'),
        ));
        $tsRepo->method('markExported')->willReturnCallback(
            static fn (string $c, string $pid, string $nodeId): TimesheetPeriod => new TimesheetPeriod(
                id: $pid,
                companyId: $c,
                periodMonth: $period->periodMonth,
                status: 'exported_t13',
                t13NodeId: $nodeId,
            ),
        );

        $absRepo = $this->createStub(AbsenceRequestRepository::class);
        $absRepo->method('listForEmployeeInRange')->willReturn([]);
        $ovRepo = $this->createStub(DayOverrideRepository::class);
        $ovRepo->method('listForEmployeeInRange')->willReturn([]);

        $wireCalls = [];
        $exporter = new WireT13VaulterExporter(
            wireTransport: static function (string $op, array $payload) use (&$wireCalls, $conn): array {
                self::assertFalse(TransactionState::isOpen($conn), 'S04: Wire RPC must run with DB transaction closed.');
                $wireCalls[] = ['op' => $op, 'payload' => $payload];

                return [
                    'node_id' => '0194f3a0-9999-7000-8000-000000000001',
                    'sha256' => hash('sha256', 'pdf'),
                    'hold_id' => '0194f3a0-9999-7000-8000-000000000002',
                    'retention_policy' => 'standard_5y',
                ];
            },
            db: $conn,
        );

        $publishedEvents = [];
        $calendarReader = new CalendarModuleAdapter();

        // PreviewT13SummaryQuery
        $preview = (new PreviewT13SummaryQuery($tsRepo, $absRepo, $ovRepo, $calendarReader))
            ->execute(new PreviewT13SummaryInput('2026-04-01'), $this->makeContext(['plan:base', 'app:attendance']));
        self::assertCount(1, $preview->rows);
        self::assertSame(10_500, $preview->rows[0]->col7WorkedMinutesTotal);

        // LockAndExportT13Action without AlwaysTwoPhase HITL => 428 confirmation_required
        $lockAction = new LockAndExportT13Action(
            timesheets: $tsRepo,
            absences: $absRepo,
            overrides: $ovRepo,
            calendarReader: $calendarReader,
            pdfRenderer: $exporter,
            legalHold: $exporter,
            db: $conn,
            outboxPublisher: static function (string $eventType, string $aggId, array $payload) use (&$publishedEvents): void {
                $publishedEvents[] = ['type' => $eventType, 'agg' => $aggId, 'payload' => $payload];
            },
        );

        try {
            $ignored = $lockAction->execute(
                new LockAndExportT13Input('2026-04-01', '0194f3a0-8888-7000-8000-000000000001'),
                $this->makeContext(['plan:base', 'app:attendance']),
            );
            unset($ignored);
            self::fail('Expected LockAndExportT13Action without at1: ticket to throw 428 confirmation_required.');
        } catch (DomainProblem $problem) {
            self::assertSame(428, $problem->httpStatus());
            self::assertSame('attendance.confirmation_required', $problem->errorCode);
            self::assertSame('confirmation_required', $problem->legacyV1Code());
        }

        // With at1: confirmation ticket => succeeds, renders t-13.typ and places Legal Hold outside DB TX
        $exported = $lockAction->execute(
            new LockAndExportT13Input('2026-04-01', '0194f3a0-8888-7000-8000-000000000001'),
            $this->makeContext(['plan:base', 'app:attendance'], idempotencyKey: 'at1:approved-t13'),
        );

        self::assertSame('exported_t13', $exported->status);
        self::assertSame('t-13.typ', $exported->template);
        self::assertCount(2, $wireCalls);
        self::assertSame('files.templates.render_to_folder', $wireCalls[0]['op']);
        self::assertSame('files.legal_hold.place', $wireCalls[1]['op']);
        self::assertCount(2, $publishedEvents);
        self::assertSame('attendance.t13.locked.v1', $publishedEvents[0]['type']);
        self::assertSame('core.finance.document_ready.v1', $publishedEvents[1]['type']);
    }

    public function test_overlapping_daterange_schedule_assignment_maps_gist_23p01_to_409_schedule_overlap(): void
    {
        $assigned = [];
        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('statement')->willReturnCallback(
            static function (string $sql, array $bindings = []) use (&$assigned): bool {
                if (str_contains($sql, 'INSERT INTO attendance.employee_schedule_assignments')) {
                    $empId = (string) $bindings[2];
                    $range = (string) $bindings[4];
                    [$fromStr, $untilStr] = explode(',', trim($range, '[]()'));
                    $from = new DateTimeImmutable($fromStr);
                    $until = new DateTimeImmutable($untilStr);

                    foreach ($assigned[$empId] ?? [] as [$ef, $eu]) {
                        if ($from < $eu && $ef < $until) {
                            $pdoEx = new PDOException('SQLSTATE[23P01]: Exclusion violation: ex_att_employee_schedule_no_overlap');
                            $pdoEx->errorInfo = ['23P01', 7, 'conflicting key value violates exclusion constraint'];
                            throw $pdoEx;
                        }
                    }

                    $assigned[$empId][] = [$from, $until];
                }

                return true;
            },
        );

        $action = new AssignWorkScheduleAction(new PgScheduleAssignmentRepository($conn));
        $ctx = $this->makeContext(['plan:base', 'app:attendance'], idempotencyKey: 'at1:assign-schedule');

        $first = $action->execute(
            new AssignWorkScheduleInput(self::EMPLOYEE_ID, '0194f3a0-5555-7000-8000-000000000001', '2026-01-01', '2026-07-01'),
            $ctx,
        );
        self::assertSame('[2026-01-01,2026-07-01)', $first->effectivePeriodDateRange);

        try {
            $ignored = $action->execute(
                new AssignWorkScheduleInput(self::EMPLOYEE_ID, '0194f3a0-5555-7000-8000-000000000002', '2026-06-01', '2026-12-31'),
                $ctx,
            );
            unset($ignored);
            self::fail('Expected overlapping DATERANGE schedule assignment to fail with 409 attendance.schedule_overlap.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('attendance.schedule_overlap', $problem->errorCode);
        }
    }

    public function test_fls_masks_medical_codes_b19_r14_and_anti_oracle_blocks_filtering(): void
    {
        $period = new TimesheetPeriod(
            id: KernelUuidV7::generate(),
            companyId: self::COMPANY_ID,
            periodMonth: new DateTimeImmutable('2026-04-01', new DateTimeZone('UTC')),
        );
        $row = new TimesheetRow(
            id: KernelUuidV7::generate(),
            companyId: self::COMPANY_ID,
            periodId: $period->id,
            employeeMemberId: self::EMPLOYEE_ID,
            employeeFullName: 'Сидорова Анна',
            employeePosition: 'Аналитик',
            personnelNumber: 'TN-0202',
            workedMinutes: WorkMinutes::fromInt(7680),
            workedDays: 16,
            absenceCodes: [
                ['date' => '2026-04-06', 'code' => AbsenceRequest::CODE_SICK_LEAVE, 'minutes' => 480],
                ['date' => '2026-04-07', 'code' => AbsenceRequest::CODE_MATERNITY, 'minutes' => 480],
                ['date' => '2026-04-08', 'code' => AbsenceRequest::CODE_VACATION, 'minutes' => 480],
            ],
        );

        $tsRepo = $this->createStub(TimesheetRepository::class);
        $tsRepo->method('findOrCreatePeriod')->willReturn($period);
        $tsRepo->method('findRowForEmployee')->willReturn($row);

        $queryWithoutFls = new GetEmployeeTimesheetQuery(
            timesheets: $tsRepo,
            medicalCodeFlsResolver: static fn (): bool => false,
        );
        $ctx = $this->makeContext(['plan:base', 'app:attendance'], channel: 'mcp');

        $out = $queryWithoutFls->execute(new GetEmployeeTimesheetInput(self::EMPLOYEE_ID, '2026-04-01'), $ctx);
        self::assertSame('***', $out->absenceCodes[0]->code);
        self::assertSame('***', $out->absenceCodes[1]->code);
        self::assertSame(AbsenceRequest::CODE_VACATION, $out->absenceCodes[2]->code);
        self::assertContains('medical_code', $out->_fls_masked_fields);

        // Anti-oracle blocks filtering by Б/19
        try {
            $ignored = $queryWithoutFls->execute(
                new GetEmployeeTimesheetInput(self::EMPLOYEE_ID, '2026-04-01', filterAbsenceCode: 'Б/19'),
                $ctx,
            );
            unset($ignored);
            self::fail('Expected filtering by Б/19 without FLS permission to raise 403.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('attendance.fls_filter_forbidden', $problem->errorCode);
        }

        // With FLS permission attendance.absence.view_medical_code => unmasked
        $queryWithFls = new GetEmployeeTimesheetQuery(
            timesheets: $tsRepo,
            medicalCodeFlsResolver: static fn (): bool => true,
        );
        $unmasked = $queryWithFls->execute(new GetEmployeeTimesheetInput(self::EMPLOYEE_ID, '2026-04-01'), $ctx);
        self::assertSame('Б/19', $unmasked->absenceCodes[0]->code);
        self::assertSame('Р/14', $unmasked->absenceCodes[1]->code);
        self::assertSame([], $unmasked->_fls_masked_fields);
    }

    public function test_missing_app_attendance_or_seat_returns_403_seat_required_and_18_mcp_tools(): void
    {
        $query = new GetProductionCalendarQuery(new CalendarModuleAdapter());

        // Missing app:attendance slot => 403 entitlements.seat_required
        try {
            $ignored = $query->execute(
                new GetProductionCalendarInput('2026-01-01', '2026-01-31'),
                $this->makeContext(['plan:base']),
            );
            unset($ignored);
            self::fail('Expected missing app:attendance slot to return 403 entitlements.seat_required.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('entitlements.seat_required', $problem->errorCode);
        }

        // Has app:attendance slot, missing personal AppSeat => 403 entitlements.seat_required
        $queryMissingPersonalSeat = new GetProductionCalendarQuery(
            calendarReader: new CalendarModuleAdapter(),
            seatVerifier: static fn (): bool => false,
        );
        try {
            $ignored = $queryMissingPersonalSeat->execute(
                new GetProductionCalendarInput('2026-01-01', '2026-01-31'),
                $this->makeContext(['plan:base', 'app:attendance']),
            );
            unset($ignored);
            self::fail('Expected missing personal AppSeat to return 403 entitlements.seat_required.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('entitlements.seat_required', $problem->errorCode);
        }

        // Manifest exposes strictly 18 valid attendance_* MCP tools
        $manifest = new AttendanceModuleManifest();
        $mcpNames = [];
        foreach ($manifest->operationClasses() as $opClass) {
            $attrs = (new ReflectionClass($opClass))->getAttributes(ExposeMcp::class);
            if ($attrs !== []) {
                /** @var ExposeMcp $mcp */
                $mcp = $attrs[0]->newInstance();
                $mcpNames[] = $mcp->name;
                self::assertMatchesRegularExpression('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $mcp->name);
                self::assertStringStartsWith('attendance_', $mcp->name);
            }
        }
        self::assertCount(18, $mcpNames);
    }

    /**
     * @param list<string> $slots
     */
    private function makeContext(
        array $slots,
        string $channel = 'in_process',
        ?string $idempotencyKey = null,
    ): OperationContext {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: 'root',
            licensedAppSlots: $slots,
            policyEpoch: 1,
            operationId: UuidV7::fromString(KernelUuidV7::generate()),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: $channel,
        );
    }
}
