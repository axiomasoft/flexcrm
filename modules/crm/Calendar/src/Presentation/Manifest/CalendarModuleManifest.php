<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Manifest;

use FlexCrm\Sdk\Access\PermissionScopes;
use Closure;
use DateTimeImmutable;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Calendar\Application\Actions\BookResourceAction;
use FlexCrm\Modules\Calendar\Application\Actions\CancelCalendarEventAction;
use FlexCrm\Modules\Calendar\Application\Actions\ManagePersonalReminderAction;
use FlexCrm\Modules\Calendar\Application\Actions\ReadScheduleWindowAction;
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
use FlexCrm\Modules\Calendar\Application\Queries\ListPersonalRemindersQuery;
use FlexCrm\Modules\Calendar\Application\Queries\ResolveProductionCalendarRangeQuery;
use FlexCrm\Modules\Calendar\Application\Services\EchoLoopSuppressionService;
use FlexCrm\Modules\Calendar\Application\Services\ValarmWakeupBridgeService;
use FlexCrm\Modules\Calendar\Domain\Contracts\CalDavSyncSupport;
use FlexCrm\Modules\Calendar\Domain\Contracts\CalendarRepository;
use FlexCrm\Modules\Calendar\Domain\Contracts\EventRepository;
use FlexCrm\Modules\Calendar\Domain\Contracts\MeetingPair;
use FlexCrm\Modules\Calendar\Domain\Contracts\ResourceBookingRepository;
use FlexCrm\Modules\Calendar\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Calendar\Domain\Contracts\WorkCalendarRepository;
use FlexCrm\Modules\Calendar\Domain\Entities\Calendar;
use FlexCrm\Modules\Calendar\Infrastructure\CalDav\SabreDavCalendarGateway;
use FlexCrm\Modules\Calendar\Infrastructure\Outbox\CalendarOutboxPublisher;
use FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg\PgEventRepository;
use FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg\PgResourceBookingRepository;
use FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg\PgWorkCalendarRepository;
use FlexCrm\Modules\Calendar\Infrastructure\Recurrence\RlanvinCalendarRruleExpander;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupDispatcher;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupIntent;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use Flex\Sdk\Entity\EntityRef;
use Flex\Sdk\Entity\EntityTypeContributor;
use Flex\Sdk\Entity\EntityTypeDescriptor;
use Flex\Sdk\Entity\EntityTypeKey;
use Flex\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\CellModuleManifest;
use Flex\Sdk\Operations\OperationContext;
use Flex\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use LogicException;
use stdClass;

/**
 * Declarative `Calendar` module manifest and composition root (`flexcrm/mod-calendar`,
 * schema `calendar.*`, RU_FEDERAL production calendar owner, PG 19 GiST resource booking,
 * SabreDAV sync, 13 canonical MCP tools).
 */
final class CalendarModuleManifest extends ServiceProvider implements CellModuleManifest, PermissionCatalogContributor, EntityTypeContributor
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

        $this->app->singleton(CalendarRepository::class, static function (Application $c) use ($dbResolver): CalendarRepository {
            $resolveDb = $dbResolver($c);

            return new class($resolveDb) implements CalendarRepository {
                /** @param Closure(): ConnectionInterface $db */
                public function __construct(private readonly Closure $db) {}

                public function listVisibleForActor(string $companyId, string $actorUserId, ?string $kind = null): array
                {
                    $sql = "SELECT c.*
                            FROM calendar.calendars c
                            WHERE c.company_id = ?::uuid
                              AND (
                                  c.owner_user_id = ?::uuid
                                  OR c.company_default_acl <> 'none'
                                  OR EXISTS (
                                      SELECT 1
                                      FROM calendar.calendar_shares s
                                      WHERE s.company_id = c.company_id
                                        AND s.calendar_id = c.id
                                        AND s.grantee_type = 'user'
                                        AND s.grantee_id = ?::uuid
                                  )
                              )";
                    $bindings = [$companyId, $actorUserId, $actorUserId];
                    if ($kind !== null && $kind !== '') {
                        $sql .= ' AND c.kind = ?';
                        $bindings[] = $kind;
                    }
                    $sql .= ' ORDER BY c.is_default DESC, c.name ASC, c.id ASC';

                    $rows = ($this->db)()->select($sql, $bindings);

                    return array_map(self::hydrate(...), $rows);
                }

                public function findById(string $companyId, string $calendarId): ?Calendar
                {
                    $row = ($this->db)()->selectOne(
                        'SELECT * FROM calendar.calendars WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1',
                        [$companyId, $calendarId],
                    );

                    return $row !== null ? self::hydrate($row) : null;
                }

                public function upsertShare(
                    string $companyId,
                    string $calendarId,
                    string $granteeType,
                    string $granteeId,
                    string $accessLevel,
                ): void {
                    ($this->db)()->statement(
                        'INSERT INTO calendar.calendar_shares (company_id, calendar_id, grantee_type, grantee_id, access_level)
                         VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?)
                         ON CONFLICT (calendar_id, grantee_type, grantee_id) DO UPDATE SET
                            access_level = EXCLUDED.access_level',
                        [$companyId, $calendarId, $granteeType, $granteeId, $accessLevel],
                    );
                }

                private static function hydrate(mixed $row): Calendar
                {
                    $d = $row instanceof stdClass ? (array) $row : (array) $row;

                    return new Calendar(
                        id: (string) ($d['id'] ?? ''),
                        companyId: (string) ($d['company_id'] ?? ''),
                        kind: (string) ($d['kind'] ?? 'personal'),
                        name: (string) ($d['name'] ?? ''),
                        ownerUserId: isset($d['owner_user_id']) && is_string($d['owner_user_id']) ? $d['owner_user_id'] : null,
                        groupId: isset($d['group_id']) && is_string($d['group_id']) ? $d['group_id'] : null,
                        caldavUri: (string) ($d['caldav_uri'] ?? ''),
                        syncTokenSeq: (int) ($d['sync_token_seq'] ?? 1),
                        ctag: (int) ($d['ctag'] ?? 1),
                        companyDefaultAcl: (string) ($d['company_default_acl'] ?? 'none'),
                        isDefault: (bool) ($d['is_default'] ?? false),
                    );
                }
            };
        });

        $this->app->singleton(EventRepository::class, static fn (Application $c): EventRepository => new PgEventRepository($dbResolver($c)));
        $this->app->singleton(ResourceBookingRepository::class, static fn (Application $c): ResourceBookingRepository => new PgResourceBookingRepository($dbResolver($c)));
        $this->app->singleton(WorkCalendarRepository::class, static fn (Application $c): WorkCalendarRepository => new PgWorkCalendarRepository($nullableDb($c)));
        $this->app->singleton(CalDavSyncSupport::class, static fn (Application $c): CalDavSyncSupport => new SabreDavCalendarGateway($nullableDb($c)));

        $outboxWriter = new OutboxWriter('integration', rejectFloats: true);
        $this->app->singleton(
            CalendarOutboxPublisher::class,
            static fn (Application $c): CalendarOutboxPublisher => new CalendarOutboxPublisher(
                sink: static function (string $eventType, string $aggregateId, array $payload, OperationContext $ctx) use ($c, $nullableDb, $outboxWriter): void {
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
                        orderingKey: 'calendar:'.$aggregateId,
                        orderingSeq: 1,
                        revision: 1,
                        traceparent: $ctx->traceparent,
                        payload: $payload,
                    );
                    $write = static function () use ($conn, $outboxWriter, $envelope): void {
                        $receipt = $outboxWriter->write($conn, $envelope);
                        if ($receipt->eventId !== $envelope->eventId) {
                            throw new LogicException('Outbox publish receipt mismatch for Calendar event.');
                        }
                    };
                    if ($conn->transactionLevel() > 0) {
                        $write();
                    } else {
                        $conn->transaction($write);
                    }
                },
            ),
        );
        $this->app->singleton(MeetingPair::class, CalendarOutboxPublisher::class);

        $this->app->singleton(WakeupScheduler::class, static function (Application $c): WakeupScheduler {
            return new class($c) implements WakeupScheduler {
                public function __construct(private readonly Application $container) {}

                public function scheduleReminder(
                    string $companyId,
                    string $eventId,
                    string $dedupeKey,
                    DateTimeImmutable $dueAtUtc,
                    int $offsetMinutes,
                ): string {
                    if (! $this->container->bound(WakeupDispatcher::class)) {
                        return UuidV7::generate();
                    }

                    /** @var WakeupDispatcher $dispatcher */
                    $dispatcher = $this->container->make(WakeupDispatcher::class);
                    $companyUuid = SdkUuidV7::fromString($companyId);
                    $zero = SdkUuidV7::fromString('00000000-0000-7000-8000-000000000000');
                    $ctx = new OperationContext(
                        appId: 'crm',
                        accountId: $companyUuid,
                        activeScopeId: $companyUuid,
                        scopeMode: 'company',
                        visibleScopeIds: [$companyUuid->value],
                        actorId: $zero,
                        activeRoleId: null,
                        scopePath: null,
                        licensedAppSlots: ['plan:base'],
                        policyEpoch: 1,
                        operationId: SdkUuidV7::fromString(UuidV7::generate()),
                        idempotencyKey: null,
                        traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
                        deadline: (int) hrtime(true) + 5_000_000_000,
                        channel: 'in_process',
                    );

                    return $dispatcher->dispatch(
                        new WakeupIntent(
                            entity: new EntityRef(EntityTypeKey::fromString('calendar.event'), $eventId),
                            wakeupType: 'calendar.valarm',
                            dedupeKey: $dedupeKey,
                            dueAt: $dueAtUtc,
                            payload: [
                                'event_id' => $eventId,
                                'offset_minutes' => $offsetMinutes,
                            ],
                        ),
                        $ctx,
                    );
                }

                public function cancelRemindersForEvent(string $companyId, string $eventId): void
                {
                    // VALARM reminders are fenced by ical_sequence and checked against event status on wakeup dispatch.
                }
            };
        });

        $this->app->singleton(EchoLoopSuppressionService::class);
        $this->app->singleton(ValarmWakeupBridgeService::class);
        $this->app->singleton(RlanvinCalendarRruleExpander::class);

        $this->app->singleton(ListPersonalRemindersQuery::class);
        $this->app->singleton(ReadScheduleWindowAction::class);
        $this->app->singleton(ManagePersonalReminderAction::class);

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
            new PermissionDefinition('calendar.calendar.view', 'calendar', 'View calendars', 'Allows listing visible calendars and reading RF production calendar ranges.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.calendar.share', 'calendar', 'Share calendars', 'Allows sharing calendars with users, departments, or groups via HITL ConfirmationGate.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
            new PermissionDefinition('calendar.event.view', 'calendar', 'View events', 'Allows reading calendar events and attendees.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.event.view_busy', 'calendar', 'View free/busy availability', 'Allows querying opaque free/busy slots without reading private event titles.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.event.create', 'calendar', 'Create events', 'Allows scheduling new calendar events.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.event.edit', 'calendar', 'Edit events', 'Allows rescheduling or modifying calendar events.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.event.respond', 'calendar', 'Respond to event RSVP', 'Allows accepting, declining, or tentatively responding to invitations.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.event.cancel', 'calendar', 'Cancel events', 'Allows cancelling events via HITL ConfirmationGate.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
            new PermissionDefinition('calendar.resource.view', 'calendar', 'View bookable resources', 'Allows listing meeting rooms, equipment, and vehicles.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.resource.book', 'calendar', 'Book resources', 'Allows reserving meeting rooms and equipment protected by GiST EXCLUDE.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.resource.manage', 'calendar', 'Manage resource bookings', 'Allows releasing or managing confirmed resource bookings via HITL ConfirmationGate.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
            new PermissionDefinition('calendar.booking.view', 'calendar', 'View booking slots', 'Allows inspecting active booking slots for resources.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.reminder.view', 'calendar', 'View personal reminders', 'Allows listing own personal reminders in the calendar workspace.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.reminder.manage', 'calendar', 'Manage personal reminders', 'Allows creating, rescheduling, and cancelling own personal reminders.', supportedScopes: PermissionScopes::WORKSPACE),
            new PermissionDefinition('calendar.work_calendar.manage', 'calendar', 'Manage production calendar exceptions', 'Allows maintaining regional holiday exceptions on Calendar-owned work calendars.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
        ];
    }

    public function permissionMetadata(): array
    {
        return [
            'calendar.calendar.view' => [
                'legacy_aliases' => ['cal.calendar.view'],
            ],
            'calendar.event.view' => [
                'legacy_aliases' => ['cal.event.view'],
                'fls_fields' => ['id', 'calendar_id', 'title', 'visibility', 'starts_at', 'ends_at', 'status', 'transparency', 'subject_ref', 'version'],
            ],
            'calendar.event.view_busy' => [
                'legacy_aliases' => ['cal.event.view_busy'],
                'fls_fields' => ['id', 'calendar_id', 'starts_at', 'ends_at', 'status', 'transparency'],
            ],
            'calendar.event.create' => [
                'legacy_aliases' => ['cal.event.create'],
            ],
            'calendar.event.edit' => [
                'legacy_aliases' => ['cal.event.edit'],
            ],
            'calendar.event.respond' => [
                'legacy_aliases' => ['cal.event.respond'],
            ],
            'calendar.resource.view' => [
                'legacy_aliases' => ['cal.resource.view'],
            ],
            'calendar.resource.manage' => [
                'legacy_aliases' => ['cal.resource.manage'],
            ],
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
                ownerApp: 'crm',
                qualifiedTable: 'calendar.events',
                displayName: 'Calendar Event',
                retentionProfile: new RetentionProfile(defaultLegalBasis: '152fz_art21', supportsLegalHold: false),
                supportsBoards: false,
                supportsSavedViews: false,
                extensions: [
                    'discussionProfile' => new DiscussionProfile(enabled: true),
                    'driveProfile' => new DriveProfile(enabled: false),
                ],
            ),
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
