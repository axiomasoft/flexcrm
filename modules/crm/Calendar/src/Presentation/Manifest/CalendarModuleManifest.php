<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Manifest;

use Closure;
use FlexCrm\Modules\Calendar\Application\Actions\BookResourceAction;
use FlexCrm\Modules\Calendar\Application\Actions\CancelCalendarEventAction;
use FlexCrm\Modules\Calendar\Application\Actions\ReleaseResourceBookingAction;
use FlexCrm\Modules\Calendar\Application\Actions\RescheduleCalendarEventAction;
use FlexCrm\Modules\Calendar\Application\Actions\RespondRsvpAction;
use FlexCrm\Modules\Calendar\Application\Actions\ScheduleCalendarEventAction;
use FlexCrm\Modules\Calendar\Application\Actions\ShareCalendarAction;
use FlexCrm\Modules\Calendar\Application\Actions\UpsertWorkCalendarExceptionsAction;
use FlexCrm\Modules\Calendar\Application\Queries\FindFreeSlotsQuery;
use FlexCrm\Modules\Calendar\Application\Queries\GetFreeBusyQuery;
use FlexCrm\Modules\Calendar\Application\Queries\ListBookableResourcesQuery;
use FlexCrm\Modules\Calendar\Application\Queries\ListBookingSlotsQuery;
use FlexCrm\Modules\Calendar\Application\Queries\ListCalendarEventsQuery;
use FlexCrm\Modules\Calendar\Application\Queries\ListCalendarsQuery;
use FlexCrm\Modules\Calendar\Application\Queries\ResolveProductionCalendarRangeQuery;
use FlexCrm\Modules\Calendar\Application\Services\EchoLoopSuppressionService;
use FlexCrm\Modules\Calendar\Application\Services\ValarmWakeupBridgeService;
use FlexCrm\Modules\Calendar\Domain\Contracts\CalDavSyncSupport;
use FlexCrm\Modules\Calendar\Domain\Contracts\EventRepository;
use FlexCrm\Modules\Calendar\Domain\Contracts\MeetingPair;
use FlexCrm\Modules\Calendar\Domain\Contracts\ResourceBookingRepository;
use FlexCrm\Modules\Calendar\Domain\Contracts\WorkCalendarRepository;
use FlexCrm\Modules\Calendar\Infrastructure\CalDav\SabreDavCalendarGateway;
use FlexCrm\Modules\Calendar\Infrastructure\Outbox\CalendarOutboxPublisher;
use FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg\PgEventRepository;
use FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg\PgResourceBookingRepository;
use FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg\PgWorkCalendarRepository;
use FlexCrm\Modules\Calendar\Infrastructure\Recurrence\RlanvinCalendarRruleExpander;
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
 * Declarative `Calendar` module manifest and composition root (`flexcrm/mod-calendar`,
 * schema `calendar.*`, RU_FEDERAL production calendar owner, PG 19 GiST resource booking,
 * SabreDAV sync, 13 canonical MCP tools).
 */
final class CalendarModuleManifest extends ServiceProvider implements ModuleManifest, PermissionCatalogContributor, EntityTypeContributor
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

        $this->app->singleton(EventRepository::class, static fn (Application $c): EventRepository => new PgEventRepository($dbResolver($c)));
        $this->app->singleton(ResourceBookingRepository::class, static fn (Application $c): ResourceBookingRepository => new PgResourceBookingRepository($dbResolver($c)));
        $this->app->singleton(WorkCalendarRepository::class, static fn (Application $c): WorkCalendarRepository => new PgWorkCalendarRepository($nullableDb($c)));
        $this->app->singleton(CalDavSyncSupport::class, static fn (Application $c): CalDavSyncSupport => new SabreDavCalendarGateway($nullableDb($c)));
        $this->app->singleton(CalendarOutboxPublisher::class);
        $this->app->singleton(MeetingPair::class, CalendarOutboxPublisher::class);
        $this->app->singleton(EchoLoopSuppressionService::class);
        $this->app->singleton(ValarmWakeupBridgeService::class);
        $this->app->singleton(RlanvinCalendarRruleExpander::class);

        foreach ($this->operationClasses() as $operationClass) {
            $this->app->singleton($operationClass);
        }
    }

    public function moduleSlug(): string
    {
        return 'calendar';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-calendar';
    }

    public function ownedSchemas(): array
    {
        return ['calendar'];
    }

    public function operationClasses(): array
    {
        return [
            ListCalendarsQuery::class,
            ListCalendarEventsQuery::class,
            GetFreeBusyQuery::class,
            FindFreeSlotsQuery::class,
            ListBookableResourcesQuery::class,
            ListBookingSlotsQuery::class,
            ResolveProductionCalendarRangeQuery::class,
            ScheduleCalendarEventAction::class,
            RescheduleCalendarEventAction::class,
            RespondRsvpAction::class,
            BookResourceAction::class,
            ReleaseResourceBookingAction::class,
            ShareCalendarAction::class,
            CancelCalendarEventAction::class,
            UpsertWorkCalendarExceptionsAction::class,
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
            new PermissionDefinition('calendar.calendar.view', 'calendar', 'View calendars', 'Allows listing visible calendars and reading RF production calendar ranges.'),
            new PermissionDefinition('calendar.calendar.share', 'calendar', 'Share calendars', 'Allows sharing calendars with users, departments, or groups via HITL ConfirmationGate.', sensitive: true),
            new PermissionDefinition('calendar.event.view', 'calendar', 'View events', 'Allows reading calendar events and attendees.'),
            new PermissionDefinition('calendar.event.view_busy', 'calendar', 'View free/busy availability', 'Allows querying opaque free/busy slots without reading private event titles.'),
            new PermissionDefinition('calendar.event.create', 'calendar', 'Create events', 'Allows scheduling new calendar events.'),
            new PermissionDefinition('calendar.event.edit', 'calendar', 'Edit events', 'Allows rescheduling or modifying calendar events.'),
            new PermissionDefinition('calendar.event.respond', 'calendar', 'Respond to event RSVP', 'Allows accepting, declining, or tentatively responding to invitations.'),
            new PermissionDefinition('calendar.event.cancel', 'calendar', 'Cancel events', 'Allows cancelling events via HITL ConfirmationGate.', sensitive: true),
            new PermissionDefinition('calendar.resource.view', 'calendar', 'View bookable resources', 'Allows listing meeting rooms, equipment, and vehicles.'),
            new PermissionDefinition('calendar.resource.book', 'calendar', 'Book resources', 'Allows reserving meeting rooms and equipment protected by GiST EXCLUDE.'),
            new PermissionDefinition('calendar.resource.manage', 'calendar', 'Manage resource bookings', 'Allows releasing or managing confirmed resource bookings via HITL ConfirmationGate.', sensitive: true),
            new PermissionDefinition('calendar.booking.view', 'calendar', 'View booking slots', 'Allows inspecting active booking slots for resources.'),
            new PermissionDefinition('calendar.work_calendar.manage', 'calendar', 'Manage production calendar exceptions', 'Allows maintaining regional holiday exceptions on Calendar-owned work calendars.', sensitive: true),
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
                typeKey: EntityTypeKey::fromString('calendar.event'),
                ownerCell: 'crm',
                qualifiedTable: 'calendar.events',
                displayName: 'Calendar Event',
                discussionProfile: new DiscussionProfile(enabled: true),
                driveProfile: new DriveProfile(enabled: false),
                retentionProfile: new RetentionProfile(supportsLegalHold402Fz: false),
                supportsBoards: false,
                supportsSavedViews: false,
            ),
        ];
    }
}
