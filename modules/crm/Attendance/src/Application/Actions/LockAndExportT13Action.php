<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Application\Services\DeviationTimesheetService;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Contracts\AbsenceRequestRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\DayOverrideRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\LegalHoldGateway;
use FlexCrm\Modules\Attendance\Domain\Entities\AbsenceRequest;
use FlexCrm\Modules\Attendance\Domain\Entities\DayOverride;
use FlexCrm\Modules\Attendance\Domain\Contracts\T13PdfRenderer;
use FlexCrm\Modules\Attendance\Domain\Contracts\TimesheetRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\T13FormColumns;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class LockAndExportT13Input
{
    public function __construct(
        public string $periodMonth,
        public string $targetFolderNodeId,
        public string $retentionPolicy = 'standard_5y',
        public int $dailyStandardMinutes = 480,
    ) {}
}

final readonly class LockAndExportT13Output
{
    /**
     * @param list<T13FormColumns> $rows
     */
    public function __construct(
        public string $periodId,
        public string $periodMonth,
        public string $status,
        public string $t13NodeId,
        public string $legalHoldId,
        public string $template,
        public array $rows,
    ) {}
}

#[Operation(
    id: 'attendance.t13.lock_and_export',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: false,
    summary: 'Lock accounting period in Tx1, render t-13.typ PDF/A-2b and place 402-FZ Legal Hold strictly outside PG TX',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/t13/lock-and-export')]
#[ExposeWire(path: '/internal/v1/attendance/t13/lock-and-export', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_lock_and_export_t13',
    description: 'Lock monthly timesheet, render Form T-13 PDF/A-2b (t-13.typ), and place 402-FZ Legal Hold (AlwaysTwoPhase at1: HITL).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.timesheet.export')]
final readonly class LockAndExportT13Action
{
    /**
     * @param (Closure(): ?ConnectionInterface)|ConnectionInterface|null $db
     * @param (Closure(string, string, array<string, mixed>, OperationContext): void)|null $outboxPublisher
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     * @param (Closure(OperationContext): bool)|null $medicalCodeFlsResolver
     */
    public function __construct(
        private TimesheetRepository $timesheets,
        private AbsenceRequestRepository $absences,
        private DayOverrideRepository $overrides,
        private WorkCalendarReader $calendarReader,
        private T13PdfRenderer $pdfRenderer,
        private LegalHoldGateway $legalHold,
        private DeviationTimesheetService $deviationService = new DeviationTimesheetService(),
        private mixed $db = null,
        private ?Closure $outboxPublisher = null,
        private ?Closure $seatVerifier = null,
        private ?Closure $medicalCodeFlsResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(LockAndExportT13Input $in, OperationContext $ctx): LockAndExportT13Output
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        // AlwaysTwoPhase ConfirmationGate ticket enforcement (428 confirmation_required)
        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'attendance.confirmation_required',
                detail: 'Locking and exporting Form T-13 requires AlwaysTwoPhase HITL confirmation (at1:).',
                httpStatusOverride: 428,
                legacyCode: 'confirmation_required',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Locking Form T-13 requires an active company.',
        );

        if (! in_array($in->retentionPolicy, ['standard_5y', 'hazardous_50y'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_retention_policy',
                detail: 'retentionPolicy must be standard_5y or hazardous_50y.',
            );
        }

        $utc = new DateTimeZone('UTC');
        $monthStart = DateTimeImmutable::createFromFormat('!Y-m-d', $in->periodMonth, $utc);
        if ($monthStart === false) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_period_month',
                detail: 'periodMonth must be YYYY-MM-01.',
            );
        }
        $monthEnd = new DateTimeImmutable($monthStart->format('Y-m-t'), $utc);
        $calendarDays = $this->calendarReader->resolveRange($monthStart, $monthEnd, $ctx);

        $canViewMedical = $this->medicalCodeFlsResolver !== null && ($this->medicalCodeFlsResolver)($ctx);

        // Tx1: Persist lock & compute T-13 columns 1..13 inside local PG transaction
        $conn = $this->resolveConnection();
        $tx1Work = function () use ($companyId, $monthStart, $monthEnd, $in, $calendarDays, $canViewMedical): array {
            $period = $this->timesheets->findOrCreatePeriod($companyId, $monthStart, forUpdate: true);
            $lockedPeriod = $this->timesheets->lockPeriod($companyId, $period->id, new DateTimeImmutable('now', new DateTimeZone('UTC')));
            $tsRows = $this->timesheets->listRowsForPeriod($companyId, $lockedPeriod->id);
            // One company-range read per table. A query per employee is an N+1 on export.
            $absencesByEmployee = self::groupAbsences($this->absences->listForCompanyInRange($companyId, $monthStart, $monthEnd));
            $overridesByEmployee = self::groupOverrides($this->overrides->listForCompanyInRange($companyId, $monthStart, $monthEnd));

            $t13RowsForPdf = [];
            $t13RowsForOutput = [];
            $rowNum = 1;
            foreach ($tsRows as $tsRow) {
                $empAbsences = $absencesByEmployee[$tsRow->employeeMemberId] ?? [];
                $empOverrides = $overridesByEmployee[$tsRow->employeeMemberId] ?? [];
                $currentRowNum = $rowNum++;
                $pdfRow = $this->deviationService->computeEmployeeT13Columns(
                    rowNumber: $currentRowNum,
                    row: $tsRow,
                    periodMonth: $monthStart,
                    dailyStandardMinutes: $in->dailyStandardMinutes,
                    calendarDays: $calendarDays,
                    absences: $empAbsences,
                    overrides: $empOverrides,
                    canViewMedicalCode: true,
                );
                $t13RowsForPdf[] = $pdfRow;
                $t13RowsForOutput[] = $canViewMedical
                    ? $pdfRow
                    : $this->deviationService->computeEmployeeT13Columns(
                        rowNumber: $currentRowNum,
                        row: $tsRow,
                        periodMonth: $monthStart,
                        dailyStandardMinutes: $in->dailyStandardMinutes,
                        calendarDays: $calendarDays,
                        absences: $empAbsences,
                        overrides: $empOverrides,
                        canViewMedicalCode: false,
                    );
            }

            return [$lockedPeriod, $t13RowsForPdf, $t13RowsForOutput];
        };

        /** @var array{0: \FlexCrm\Modules\Attendance\Domain\Entities\TimesheetPeriod, 1: list<T13FormColumns>, 2: list<T13FormColumns>} $tx1Result */
        $tx1Result = $conn !== null ? $conn->transaction($tx1Work) : $tx1Work();
        [$lockedPeriod, $t13RowsForPdf, $t13RowsForOutput] = $tx1Result;

        // S04 barrier: confirm DB transaction is closed BEFORE calling apps/files Wire RPCs
        if ($conn !== null && TransactionState::isOpen($conn)) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'attendance.s04_external_io_in_tx',
                detail: 'S04 invariant violated: DB transaction remained open before Wire export.',
                httpStatusOverride: 500,
            );
        }

        // External Wire calls strictly outside PG TX: render t-13.typ (PDF/A-2b) + place 402-FZ Legal Hold
        $periodYmd = $lockedPeriod->periodMonth->format('Y-m-01');
        $rendered = $this->pdfRenderer->renderToFolder(
            periodMonthYmd: $periodYmd,
            rows: $t13RowsForPdf,
            targetFolderNodeId: $in->targetFolderNodeId,
            ctx: $ctx,
        );
        $hold = $this->legalHold->placeHold(
            nodeId: $rendered['node_id'],
            periodMonthYmd: $periodYmd,
            retentionPolicy: $in->retentionPolicy,
            ctx: $ctx,
        );

        // Tx2: Reconcile exported node ID and publish Outbox events
        $tx2Work = function () use ($companyId, $lockedPeriod, $rendered, $hold, $periodYmd, $ctx): \FlexCrm\Modules\Attendance\Domain\Entities\TimesheetPeriod {
            $exported = $this->timesheets->markExported($companyId, $lockedPeriod->id, $rendered['node_id']);

            if ($this->outboxPublisher !== null) {
                ($this->outboxPublisher)('attendance.t13.locked.v1', $exported->id, [
                    'period_id' => $exported->id,
                    'period_month' => $periodYmd,
                    't13_node_id' => $rendered['node_id'],
                    'legal_hold_id' => $hold['hold_id'],
                    'template' => $rendered['template'],
                ], $ctx);
                ($this->outboxPublisher)('core.finance.document_ready.v1', $rendered['node_id'], [
                    'document_kind' => 't13_timesheet',
                    'period_id' => $exported->id,
                    'period_month' => $periodYmd,
                    'vaulter_node_id' => $rendered['node_id'],
                    'sha256' => $rendered['sha256'],
                    'legal_hold_id' => $hold['hold_id'],
                ], $ctx);
            }

            return $exported;
        };

        $exportedPeriod = $conn !== null ? $conn->transaction($tx2Work) : $tx2Work();

        return new LockAndExportT13Output(
            periodId: $exportedPeriod->id,
            periodMonth: $periodYmd,
            status: $exportedPeriod->status,
            t13NodeId: $rendered['node_id'],
            legalHoldId: $hold['hold_id'],
            template: $rendered['template'],
            rows: $t13RowsForOutput,
        );
    }

    private function resolveConnection(): ?ConnectionInterface
    {
        if ($this->db instanceof ConnectionInterface) {
            return $this->db;
        }
        if ($this->db instanceof Closure) {
            $resolved = ($this->db)();

            return $resolved instanceof ConnectionInterface ? $resolved : null;
        }

        return null;
    }

    /**
     * @param list<AbsenceRequest> $absences
     * @return array<string, list<AbsenceRequest>>
     */
    private static function groupAbsences(array $absences): array
    {
        $grouped = [];
        foreach ($absences as $absence) {
            $grouped[$absence->employeeMemberId][] = $absence;
        }

        return $grouped;
    }

    /**
     * @param list<DayOverride> $overrides
     * @return array<string, list<DayOverride>>
     */
    private static function groupOverrides(array $overrides): array
    {
        $grouped = [];
        foreach ($overrides as $override) {
            $grouped[$override->employeeMemberId][] = $override;
        }

        return $grouped;
    }
}
