<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Presentation\Manifest;

use Closure;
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
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\ModuleManifest;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

/**
 * Declarative `Attendance` module manifest and composition root (`flexcrm/mod-attendance`,
 * schema `attendance.*`, `app:attendance` TariffGate, PG 19 GiST DATERANGE schedule assignment,
 * TK RF Art. 95/120, Form № Т-13, 4-contour FLS over medical codes, 18 canonical MCP tools).
 */
final class AttendanceModuleManifest extends ServiceProvider implements ModuleManifest, PermissionCatalogContributor, EntityTypeContributor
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

        $this->app->singleton(WorkScheduleRepository::class, static fn (Application $c): WorkScheduleRepository => new PgWorkScheduleRepository($dbResolver($c)));
        $this->app->singleton(ScheduleAssignmentRepository::class, static fn (Application $c): ScheduleAssignmentRepository => new PgScheduleAssignmentRepository($dbResolver($c)));
        $this->app->singleton(AbsenceRequestRepository::class, static fn (Application $c): AbsenceRequestRepository => new PgAbsenceRequestRepository($dbResolver($c)));
        $this->app->singleton(DayOverrideRepository::class, static fn (Application $c): DayOverrideRepository => new PgDayOverrideRepository($dbResolver($c)));
        $this->app->singleton(TimesheetRepository::class, static fn (Application $c): TimesheetRepository => new PgTimesheetRepository($dbResolver($c)));
        $this->app->singleton(WorkCalendarReader::class, CalendarModuleAdapter::class);
        $this->app->singleton(WireT13VaulterExporter::class, static fn (Application $c): WireT13VaulterExporter => new WireT13VaulterExporter(db: $nullableDb($c)));
        $this->app->singleton(T13PdfRenderer::class, WireT13VaulterExporter::class);
        $this->app->singleton(LegalHoldGateway::class, WireT13VaulterExporter::class);
        $this->app->singleton(TkRfHolidayRuleService::class);
        $this->app->singleton(DeviationTimesheetService::class);

        foreach ($this->operationClasses() as $operationClass) {
            $this->app->singleton($operationClass);
        }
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
            new PermissionDefinition('attendance.calendar.view', 'attendance', 'View production calendar', 'Allows reading RF production calendar from Calendar via Attendance.'),
            new PermissionDefinition('attendance.schedule.view', 'attendance', 'View work schedules', 'Allows listing company work schedules.'),
            new PermissionDefinition('attendance.schedule.assign', 'attendance', 'Assign work schedules', 'Allows assigning employee work schedules via ConfirmationGate HITL.', sensitive: true),
            new PermissionDefinition('attendance.timesheet.view_own', 'attendance', 'View own timesheet', 'Allows viewing authenticated employee monthly timesheet.'),
            new PermissionDefinition('attendance.timesheet.view_others', 'attendance', 'View employee timesheets', 'Allows viewing team availability, employee timesheets, and Form T-13 previews.'),
            new PermissionDefinition('attendance.timesheet.export', 'attendance', 'Lock and export Form T-13', 'Allows locking accounting period, rendering t-13.typ PDF/A-2b, and placing 402-FZ Legal Hold.', sensitive: true),
            new PermissionDefinition('attendance.day_session.record', 'attendance', 'Record workday sessions', 'Allows starting, pausing, and stopping own workday sessions.'),
            new PermissionDefinition('attendance.day_session.confirm', 'attendance', 'Confirm workday sessions', 'Allows viewing pending confirmations and confirming workday sessions via HITL.', sensitive: true),
            new PermissionDefinition('attendance.absence.request', 'attendance', 'Request absence', 'Allows submitting vacation, sick leave, and other absence requests.'),
            new PermissionDefinition('attendance.absence.approve', 'attendance', 'Approve absence', 'Allows approving or rejecting absence requests via HITL.', sensitive: true),
            new PermissionDefinition('attendance.absence.view_medical_code', 'attendance', 'View medical absence codes (FLS)', '4-contour FLS gate permitting unmasked viewing and filtering of medical codes Б/19 and Р/14.', sensitive: true),
            new PermissionDefinition('attendance.correction.request', 'attendance', 'Request time correction', 'Allows requesting retroactive workday corrections via HITL.'),
            new PermissionDefinition('attendance.correction.approve', 'attendance', 'Approve time correction', 'Allows approving time correction requests via HITL.', sensitive: true),
            new PermissionDefinition('attendance.override.record', 'attendance', 'Record day override', 'Allows recording manual T-13 day overrides via HITL.', sensitive: true),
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
                ownerCell: 'crm',
                qualifiedTable: 'attendance.timesheet_periods',
                displayName: 'Timesheet Period (T-13)',
                discussionProfile: new DiscussionProfile(enabled: false),
                driveProfile: new DriveProfile(enabled: true, profileCode: 'attendance_t13_archive'),
                retentionProfile: new RetentionProfile(supportsLegalHold402Fz: true),
                supportsBoards: false,
                supportsSavedViews: false,
            ),
        ];
    }
}
