<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Presentation\Manifest;

use FlexCrm\Sdk\Access\PermissionScopes;
use Closure;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use Flex\Kernel\Scope\ScopeMode;
use Flex\Outbox\Writer\OutboxWriter;
use Flex\Wire\Client\WireClient;
use Flex\Wire\Client\WireDeadlineBudget;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\Signing\WireHeaderConfig;
use Flex\Wire\WireOperation;
use Flex\Wire\WireOutcome;
use FlexCrm\Modules\Attendance\Application\Actions\ApproveAbsenceAction;
use FlexCrm\Modules\Attendance\Application\Actions\ApproveTimeCorrectionAction;
use FlexCrm\Modules\Attendance\Application\Actions\AssignWorkScheduleAction;
use FlexCrm\Modules\Attendance\Application\Actions\ConfirmDaySessionAction;
use FlexCrm\Modules\Attendance\Application\Actions\LockAndExportT13Action;
use FlexCrm\Modules\Attendance\Application\Actions\PauseWorkDayAction;
use FlexCrm\Modules\Attendance\Application\Actions\RecordDayOverrideAction;
use FlexCrm\Modules\Attendance\Application\Actions\RequestAbsenceAction;
use FlexCrm\Modules\Attendance\Application\Actions\RequestTimeCorrectionAction;
use FlexCrm\Modules\Attendance\Application\Actions\StartWorkDayAction;
use FlexCrm\Modules\Attendance\Application\Actions\StopWorkDayAction;
use FlexCrm\Modules\Attendance\Application\Queries\GetEmployeeTimesheetQuery;
use FlexCrm\Modules\Attendance\Application\Queries\GetMyTimesheetQuery;
use FlexCrm\Modules\Attendance\Application\Queries\GetProductionCalendarQuery;
use FlexCrm\Modules\Attendance\Application\Queries\GetTeamAvailabilityQuery;
use FlexCrm\Modules\Attendance\Application\Queries\ListPendingDayConfirmationsQuery;
use FlexCrm\Modules\Attendance\Application\Queries\ListWorkSchedulesQuery;
use FlexCrm\Modules\Attendance\Application\Queries\PreviewT13SummaryQuery;
use FlexCrm\Modules\Attendance\Application\Services\DeviationTimesheetService;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Contracts\AbsenceRequestRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\DayOverrideRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\LegalHoldGateway;
use FlexCrm\Modules\Attendance\Domain\Contracts\ScheduleAssignmentRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\T13PdfRenderer;
use FlexCrm\Modules\Attendance\Domain\Contracts\TimesheetRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Attendance\Domain\Contracts\WorkScheduleRepository;
use FlexCrm\Modules\Attendance\Infrastructure\Calendar\CalendarModuleAdapter;
use FlexCrm\Modules\Attendance\Infrastructure\Files\WireT13VaulterExporter;
use FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg\PgAbsenceRequestRepository;
use FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg\PgDayOverrideRepository;
use FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg\PgScheduleAssignmentRepository;
use FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg\PgTimesheetRepository;
use FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg\PgWorkScheduleRepository;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use Flex\Sdk\Entity\EntityTypeContributor;
use Flex\Sdk\Entity\EntityTypeDescriptor;
use Flex\Sdk\Entity\EntityTypeKey;
use Flex\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\CellModuleManifest;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use LogicException;

/**
 * Declarative `Attendance` module manifest and composition root (`flexcrm/mod-attendance`,
 * schema `attendance.*`, `app:attendance` TariffGate, PG 19 GiST DATERANGE schedule assignment,
 * TK RF Art. 95/120, Form № Т-13, 4-contour FLS over medical codes, 18 canonical MCP tools).
 */
final class AttendanceModuleManifest extends ServiceProvider implements CellModuleManifest, PermissionCatalogContributor, EntityTypeContributor
{
    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());

        $dbResolver = static fn (Application $c): Closure => static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant');
        $nullableDb = static fn (Application $c): Closure => static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class)
            ? $c->make(DatabaseManager::class)->connection('tenant')
            : null;

        $outboxWriter = new OutboxWriter('integration', rejectFloats: true);
        $outboxPublisher = static fn (Application $c): Closure => static function (
            string $eventType,
            string $aggregateId,
            array $payload,
            OperationContext $ctx,
        ) use ($c, $nullableDb, $outboxWriter): void {
            $conn = ($nullableDb($c))();
            if ($conn === null) {
                return;
            }
            $companyId = $ctx->activeScopeId?->value ?? $ctx->accountId->value;
            $envelope = $outboxWriter->buildEnvelope(
                eventId: UuidV7::generate(),
                eventType: $eventType,
                producerCell: 'crm',
                routingScope: 'intra_account',
                accountId: $ctx->accountId->value,
                scopeId: $ctx->activeScopeId?->value,
                originScopeType: $ctx->activeScopeId !== null ? 'company' : 'account',
                originScopeId: $companyId,
                actorType: 'human',
                actorId: $ctx->actorId->value,
                activeRoleId: $ctx->activeRoleId?->value,
                orderingKey: 'attendance:'.$aggregateId,
                orderingSeq: 1,
                revision: 1,
                traceparent: $ctx->traceparent,
                payload: $payload,
            );
            $write = static function () use ($conn, $outboxWriter, $envelope): void {
                $receipt = $outboxWriter->write($conn, $envelope);
                if ($receipt->eventId !== $envelope->eventId) {
                    throw new LogicException('Outbox publish receipt mismatch for Attendance event.');
                }
            };
            if ($conn->transactionLevel() > 0) {
                $write();
            } else {
                $conn->transaction($write);
            }
        };

        $medicalCodeFlsResolver = static fn (Application $c): Closure => static function (OperationContext $ctx) use ($c): bool {
            $tokenClass = 'FlexCrm\\Modules\\Access\\Domain\\ValueObjects\\AuthzContextToken';
            if ($c->bound($tokenClass)) {
                $token = $c->make($tokenClass);
                if (is_object($token) && method_exists($token, 'hasPermission')) {
                    return (bool) $token->hasPermission(DeviationTimesheetService::MEDICAL_FLS_PERMISSION);
                }
            }

            return false;
        };

        $this->app->singleton(WorkScheduleRepository::class, static fn (Application $c): WorkScheduleRepository => new PgWorkScheduleRepository($dbResolver($c)));
        $this->app->singleton(ScheduleAssignmentRepository::class, static fn (Application $c): ScheduleAssignmentRepository => new PgScheduleAssignmentRepository($dbResolver($c)));
        $this->app->singleton(AbsenceRequestRepository::class, static fn (Application $c): AbsenceRequestRepository => new PgAbsenceRequestRepository($dbResolver($c)));
        $this->app->singleton(DayOverrideRepository::class, static fn (Application $c): DayOverrideRepository => new PgDayOverrideRepository($dbResolver($c)));
        $this->app->singleton(TimesheetRepository::class, static fn (Application $c): TimesheetRepository => new PgTimesheetRepository($dbResolver($c)));
        $this->app->singleton(WorkCalendarReader::class, CalendarModuleAdapter::class);
        $this->app->singleton(WireT13VaulterExporter::class, static function (Application $c) use ($nullableDb): WireT13VaulterExporter {
            $wireTransport = $c->bound(WireClient::class)
                ? static function (string $operation, array $payload, OperationContext $ctx) use ($c): array {
                    /** @var WireClient $wire */
                    $wire = $c->make(WireClient::class);
                    $headers = $c->bound(WireHeaderConfig::class)
                        ? $c->make(WireHeaderConfig::class)
                        : new WireHeaderConfig('X-Flex-Wire', 'crm', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central');
                    $wireOp = match ($operation) {
                        WireT13VaulterExporter::RENDER_WIRE_OPERATION => new WireOperation($operation, 'POST', '/internal/v1/files/templates/render-to-folder', true),
                        WireT13VaulterExporter::LEGAL_HOLD_WIRE_OPERATION => new WireOperation($operation, 'POST', '/internal/v1/files/legal-holds/place', true),
                        default => throw new DomainProblem(
                            category: ProblemCategory::Internal,
                            errorCode: 'attendance.unsupported_wire_operation',
                            detail: sprintf('Unsupported Wire operation "%s".', $operation),
                        ),
                    };
                    $scopeMode = match ($ctx->scopeMode) {
                        'holding_subtree' => ScopeMode::HoldingSubtree->value,
                        'holding_all' => ScopeMode::HoldingAll->value,
                        'system' => ScopeMode::System->value,
                        default => ScopeMode::Scoped->value,
                    };
                    $wireCtx = $c->bound(WireContext::class)
                        ? $c->make(WireContext::class)
                        : WireContext::fromClaims([
                            'account_id' => $ctx->accountId->value,
                            'incarnation' => 'v1',
                            $headers->scopeIdClaim => $ctx->activeScopeId?->value,
                            $headers->scopeModeClaim => $scopeMode,
                            'actor_id' => $ctx->actorId->value,
                            'active_role_id' => $ctx->activeRoleId?->value,
                            'active_role_slug' => $ctx->activeRoleId !== null ? 'attendance_exporter' : null,
                            'role_revision' => 1,
                            'policy_epoch' => max(1, $ctx->policyEpoch),
                            'access_epoch' => 1,
                            'org_epoch' => 1,
                            'issuer_cell' => 'crm',
                            'audience_cell' => 'files',
                            'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
                            'nonce' => bin2hex(random_bytes(16)),
                            'hop_count' => 0,
                        ], $headers);
                    $remainingMs = max(WireDeadlineBudget::CALLER_MIN_MS, min(WireDeadlineBudget::MAX_MS, $ctx->remainingBudgetMs((int) hrtime(true))));
                    $receipt = $wire->call(
                        operation: $wireOp,
                        context: $wireCtx,
                        operationId: $ctx->operationId->value,
                        idempotencyKey: $ctx->idempotencyKey,
                        json: json_encode($payload === [] ? (object) [] : $payload, JSON_THROW_ON_ERROR),
                        traceparent: $ctx->traceparent,
                        budget: WireDeadlineBudget::start($remainingMs),
                    );
                    if ($receipt->result->outcome !== WireOutcome::Applied) {
                        throw new DomainProblem(
                            category: ProblemCategory::Internal,
                            errorCode: 'attendance.files_wire_failed',
                            detail: sprintf('Wire call "%s" failed with status %d.', $operation, $receipt->result->status),
                            httpStatusOverride: 502,
                        );
                    }

                    return $receipt->result->data !== null
                        ? (array) json_decode(json_encode($receipt->result->data, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)
                        : [];
                }
                : null;

            return new WireT13VaulterExporter(
                wireTransport: $wireTransport,
                db: $nullableDb($c),
            );
        });
        $this->app->singleton(T13PdfRenderer::class, WireT13VaulterExporter::class);
        $this->app->singleton(LegalHoldGateway::class, WireT13VaulterExporter::class);
        $this->app->singleton(TkRfHolidayRuleService::class);
        $this->app->singleton(DeviationTimesheetService::class);

        $this->app->singleton(GetProductionCalendarQuery::class);
        $this->app->singleton(ListWorkSchedulesQuery::class);
        $this->app->singleton(GetMyTimesheetQuery::class);
        $this->app->singleton(ListPendingDayConfirmationsQuery::class);

        $this->app->singleton(
            GetEmployeeTimesheetQuery::class,
            static fn (Application $c): GetEmployeeTimesheetQuery => new GetEmployeeTimesheetQuery(
                timesheets: $c->make(TimesheetRepository::class),
                deviationService: $c->make(DeviationTimesheetService::class),
                medicalCodeFlsResolver: $medicalCodeFlsResolver($c),
            ),
        );
        $this->app->singleton(
            GetTeamAvailabilityQuery::class,
            static fn (Application $c): GetTeamAvailabilityQuery => new GetTeamAvailabilityQuery(
                timesheets: $c->make(TimesheetRepository::class),
                deviationService: $c->make(DeviationTimesheetService::class),
                medicalCodeFlsResolver: $medicalCodeFlsResolver($c),
            ),
        );
        $this->app->singleton(
            PreviewT13SummaryQuery::class,
            static fn (Application $c): PreviewT13SummaryQuery => new PreviewT13SummaryQuery(
                timesheets: $c->make(TimesheetRepository::class),
                absences: $c->make(AbsenceRequestRepository::class),
                overrides: $c->make(DayOverrideRepository::class),
                calendarReader: $c->make(WorkCalendarReader::class),
                deviationService: $c->make(DeviationTimesheetService::class),
                medicalCodeFlsResolver: $medicalCodeFlsResolver($c),
            ),
        );

        $this->app->singleton(
            StartWorkDayAction::class,
            static fn (Application $c): StartWorkDayAction => new StartWorkDayAction(
                overrides: $c->make(DayOverrideRepository::class),
                outboxPublisher: $outboxPublisher($c),
            ),
        );
        $this->app->singleton(
            PauseWorkDayAction::class,
            static fn (Application $c): PauseWorkDayAction => new PauseWorkDayAction(
                overrides: $c->make(DayOverrideRepository::class),
                outboxPublisher: $outboxPublisher($c),
            ),
        );
        $this->app->singleton(
            StopWorkDayAction::class,
            static fn (Application $c): StopWorkDayAction => new StopWorkDayAction(
                overrides: $c->make(DayOverrideRepository::class),
                outboxPublisher: $outboxPublisher($c),
            ),
        );
        $this->app->singleton(
            RequestAbsenceAction::class,
            static fn (Application $c): RequestAbsenceAction => new RequestAbsenceAction(
                absences: $c->make(AbsenceRequestRepository::class),
                outboxPublisher: $outboxPublisher($c),
            ),
        );
        $this->app->singleton(
            RequestTimeCorrectionAction::class,
            static fn (Application $c): RequestTimeCorrectionAction => new RequestTimeCorrectionAction(
                overrides: $c->make(DayOverrideRepository::class),
                outboxPublisher: $outboxPublisher($c),
            ),
        );
        $this->app->singleton(
            ConfirmDaySessionAction::class,
            static fn (Application $c): ConfirmDaySessionAction => new ConfirmDaySessionAction(
                overrides: $c->make(DayOverrideRepository::class),
                outboxPublisher: $outboxPublisher($c),
            ),
        );
        $this->app->singleton(
            ApproveAbsenceAction::class,
            static fn (Application $c): ApproveAbsenceAction => new ApproveAbsenceAction(
                absences: $c->make(AbsenceRequestRepository::class),
                outboxPublisher: $outboxPublisher($c),
            ),
        );
        $this->app->singleton(
            ApproveTimeCorrectionAction::class,
            static fn (Application $c): ApproveTimeCorrectionAction => new ApproveTimeCorrectionAction(
                overrides: $c->make(DayOverrideRepository::class),
                outboxPublisher: $outboxPublisher($c),
            ),
        );
        $this->app->singleton(
            AssignWorkScheduleAction::class,
            static fn (Application $c): AssignWorkScheduleAction => new AssignWorkScheduleAction(
                assignments: $c->make(ScheduleAssignmentRepository::class),
                outboxPublisher: $outboxPublisher($c),
            ),
        );
        $this->app->singleton(
            RecordDayOverrideAction::class,
            static fn (Application $c): RecordDayOverrideAction => new RecordDayOverrideAction(
                overrides: $c->make(DayOverrideRepository::class),
                outboxPublisher: $outboxPublisher($c),
            ),
        );
        $this->app->singleton(
            LockAndExportT13Action::class,
            static fn (Application $c): LockAndExportT13Action => new LockAndExportT13Action(
                timesheets: $c->make(TimesheetRepository::class),
                absences: $c->make(AbsenceRequestRepository::class),
                overrides: $c->make(DayOverrideRepository::class),
                calendarReader: $c->make(WorkCalendarReader::class),
                pdfRenderer: $c->make(T13PdfRenderer::class),
                legalHold: $c->make(LegalHoldGateway::class),
                deviationService: $c->make(DeviationTimesheetService::class),
                db: $nullableDb($c),
                outboxPublisher: $outboxPublisher($c),
                medicalCodeFlsResolver: $medicalCodeFlsResolver($c),
            ),
        );
    }

    public function moduleSlug(): string
    {
        return 'attendance';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-attendance';
    }

    public function ownedSchemas(): array
    {
        return ['attendance'];
    }

    public function operationClasses(): array
    {
        return [
            GetProductionCalendarQuery::class,
            ListWorkSchedulesQuery::class,
            GetMyTimesheetQuery::class,
            GetEmployeeTimesheetQuery::class,
            GetTeamAvailabilityQuery::class,
            ListPendingDayConfirmationsQuery::class,
            PreviewT13SummaryQuery::class,
            StartWorkDayAction::class,
            PauseWorkDayAction::class,
            StopWorkDayAction::class,
            RequestAbsenceAction::class,
            RequestTimeCorrectionAction::class,
            ConfirmDaySessionAction::class,
            ApproveAbsenceAction::class,
            ApproveTimeCorrectionAction::class,
            AssignWorkScheduleAction::class,
            RecordDayOverrideAction::class,
            LockAndExportT13Action::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return self::class;
    }

    public function entityTypeContributors(): array
    {
        return [self::class];
    }

    public function permissionCatalogContributors(): array
    {
        return [self::class];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition('attendance.calendar.view', 'attendance', 'View production calendar', 'Allows reading RF production calendar from Calendar via Attendance.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('attendance.schedule.view', 'attendance', 'View work schedules', 'Allows listing company work schedules.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('attendance.schedule.assign', 'attendance', 'Assign work schedules', 'Allows assigning employee work schedules via ConfirmationGate HITL.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
            new PermissionDefinition('attendance.timesheet.view_own', 'attendance', 'View own timesheet', 'Allows viewing authenticated employee monthly timesheet.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('attendance.timesheet.view_others', 'attendance', 'View employee timesheets', 'Allows viewing team availability, employee timesheets, and Form T-13 previews.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('attendance.timesheet.export', 'attendance', 'Lock and export Form T-13', 'Allows locking accounting period, rendering t-13.typ PDF/A-2b, and placing 402-FZ Legal Hold.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
            new PermissionDefinition('attendance.day_session.record', 'attendance', 'Record workday sessions', 'Allows starting, pausing, and stopping own workday sessions.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('attendance.day_session.confirm', 'attendance', 'Confirm workday sessions', 'Allows viewing pending confirmations and confirming workday sessions via HITL.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
            new PermissionDefinition('attendance.absence.request', 'attendance', 'Request absence', 'Allows submitting vacation, sick leave, and other absence requests.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('attendance.absence.approve', 'attendance', 'Approve absence', 'Allows approving or rejecting absence requests via HITL.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
            new PermissionDefinition('attendance.absence.view_medical_code', 'attendance', 'View medical absence codes (FLS)', '4-contour FLS gate permitting unmasked viewing and filtering of medical codes Б/19 and Р/14.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
            new PermissionDefinition('attendance.correction.request', 'attendance', 'Request time correction', 'Allows requesting retroactive workday corrections via HITL.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('attendance.correction.approve', 'attendance', 'Approve time correction', 'Allows approving time correction requests via HITL.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
            new PermissionDefinition('attendance.override.record', 'attendance', 'Record day override', 'Allows recording manual T-13 day overrides via HITL.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }

    public function entityTypes(): array
    {
        return [
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('attendance.timesheet'),
                ownerApp: 'crm',
                qualifiedTable: 'attendance.timesheet_periods',
                displayName: 'Timesheet Period (T-13)',
                retentionProfile: new RetentionProfile(defaultLegalBasis: '152fz_art21', supportsLegalHold: true),
                supportsBoards: false,
                supportsSavedViews: false,
                extensions: [
                    'discussionProfile' => new DiscussionProfile(enabled: false),
                    'driveProfile' => new DriveProfile(enabled: true, profileCode: 'attendance_t13_archive'),
                ],
            ),
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
