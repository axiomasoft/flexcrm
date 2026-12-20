<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use App\Operations\OperationReceiptStore;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Calendar\Application\Actions\ManagePersonalReminderAction;
use FlexCrm\Modules\Calendar\Application\Queries\ListPersonalRemindersQuery;
use FlexCrm\Modules\Calendar\Application\Services\BookResourceHandler;
use FlexCrm\Modules\Calendar\Contracts as Port;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories as Repository;
use FlexCrm\Modules\Calendar\Application\Services\MeetingPairService;
use FlexCrm\Modules\Sales\Contracts\PairedCalendarEvent;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\ServiceProvider;

final class CalendarServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            Port\MeetingPairSync::class => Repository\PgCalendarEventRepository::class,
            PairedCalendarEvent::class => MeetingPairService::class,
            Port\PublicBookingStore::class => Repository\PgPublicBookingRepository::class,
            Port\PublicBookingRateLimiter::class => Repository\RedisPublicBookingRateLimiter::class,
            Port\CalendarWakeupStore::class => Repository\PgCalendarWakeupRepository::class,
            Port\CaldavPasswordStore::class => Repository\PgCaldavPasswordRepository::class,
            Port\CalDavTransport::class => HttpCalDavTransport::class,
            Port\CaldavCodec::class => CaldavEventCodec::class,
            Port\SyncSecretCipher::class => SodiumSyncSecretCipher::class,
            Port\SyncKeyRing::class => CalendarSyncKeys::class,
            Port\CanonicalCalendarJson::class => JcsCanonicalCalendarJson::class,
        ] as $port => $repository) {
            $this->app->bind($port, $repository);
        }

        $this->app->singleton(Repository\PgCalendarRepository::class);
        $this->app->singleton(Repository\PgResourceBookingRepository::class);
        $this->app->singleton(Repository\PgCalendarEventRepository::class);
        $this->app->singleton(Repository\PgCaldavObjectRepository::class);
        $this->app->singleton(Repository\PgCalendarSyncRepository::class);

        $this->app->bind(Port\CalendarEventStore::class, static function ($app): Port\CalendarEventStore {
            $inner = $app->make(Repository\PgCalendarEventRepository::class);
            $stateGuard = $app->make(StateMachineSqlGuard::class);

            return new class($inner, $stateGuard) implements Port\CalendarEventStore {
                public function __construct(
                    private readonly Repository\PgCalendarEventRepository $inner,
                    private readonly StateMachineSqlGuard $stateGuard,
                ) {}

                public function event(Connection $db, string $id, bool $lock = false): object
                {
                    return $this->inner->event($db, $id, $lock);
                }

                public function save(Connection $db, string $company, string $id, array $fields): object
                {
                    if (!array_key_exists('status', $fields)) {
                        return $this->inner->save($db, $company, $id, $fields);
                    }

                    $table = (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.events') IS NOT NULL", [], false)
                        ? 'calendar.events'
                        : 'office_ops.cal_events';

                    return $this->stateGuard->runGuarded(
                        'calendar.event',
                        [$table],
                        fn (): object => $this->inner->save($db, $company, $id, $fields),
                        $db,
                    );
                }

                public function window(Connection $db, string $calendar, DateTimeImmutable $from, DateTimeImmutable $until): array
                {
                    return $this->inner->window($db, $calendar, $from, $until);
                }

                public function beyondHorizon(Connection $db, string $calendar, DateTimeImmutable $until): array
                {
                    return $this->inner->beyondHorizon($db, $calendar, $until);
                }

                public function replaceFuture(Connection $db, object $event, DateTimeImmutable $from, array $instances): void
                {
                    $this->inner->replaceFuture($db, $event, $from, $instances);
                }

                public function overrides(Connection $db, string $id): array
                {
                    return $this->inner->overrides($db, $id);
                }

                public function override(Connection $db, object $event, DateTimeImmutable $occurrence, string $local, array $fields): void
                {
                    $this->inner->override($db, $event, $occurrence, $local, $fields);
                }

                public function replaceOverrides(Connection $db, object $event, array $overrides): void
                {
                    $this->inner->replaceOverrides($db, $event, $overrides);
                }

                public function moveOverrides(Connection $db, object $event, string $newId, DateTimeImmutable $from): void
                {
                    $this->inner->moveOverrides($db, $event, $newId, $from);
                }

                public function respond(Connection $db, string $company, string $id, string $actor, string $status): bool
                {
                    return $this->inner->respond($db, $company, $id, $actor, $status);
                }

                public function syncAttendees(Connection $db, string $company, string $eventId, array $userIds): array
                {
                    return $this->inner->syncAttendees($db, $company, $eventId, $userIds);
                }

                public function attendees(Connection $db, string $company, string $eventId): array
                {
                    return $this->inner->attendees($db, $company, $eventId);
                }

                public function isAttendee(Connection $db, string $company, string $eventId, string $actorId): bool
                {
                    return $this->inner->isAttendee($db, $company, $eventId, $actorId);
                }

                public function bumpVersion(Connection $db, string $company, string $id): object
                {
                    return $this->inner->bumpVersion($db, $company, $id);
                }

                public function activeBookingResourceId(Connection $db, string $company, string $eventId): ?string
                {
                    return $this->inner->activeBookingResourceId($db, $company, $eventId);
                }
            };
        });

        $this->app->bind(Port\CaldavObjectStore::class, static function ($app): Port\CaldavObjectStore {
            $legacy = $app->make(Repository\PgCaldavObjectRepository::class);
            $stateGuard = $app->make(StateMachineSqlGuard::class);

            return new class($legacy, $stateGuard) implements Port\CaldavObjectStore {
                public function __construct(
                    private readonly Repository\PgCaldavObjectRepository $legacy,
                    private readonly StateMachineSqlGuard $stateGuard,
                ) {}

                public function byUri(Connection $db, string $calendar, string $uri): ?object
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->byUri($db, $calendar, $uri);
                    }

                    return $db->table('calendar.events')->useWritePdo()->where('calendar_id', $calendar)
                        ->whereNotNull('ical_object_uri')->where('status', '<>', 'cancelled')
                        ->where('ical_object_uri', $uri)->first();
                }

                public function byUid(Connection $db, string $calendar, string $uid): ?object
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->byUid($db, $calendar, $uid);
                    }

                    return $db->table('calendar.events')->useWritePdo()->where(['calendar_id' => $calendar, 'ical_uid' => $uid])->first();
                }

                public function objects(Connection $db, string $calendar): array
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->objects($db, $calendar);
                    }

                    return $db->table('calendar.events')->useWritePdo()->where('calendar_id', $calendar)
                        ->whereNotNull('ical_object_uri')->where('status', '<>', 'cancelled')
                        ->orderBy('ical_object_uri')->limit(1000)->get()->all();
                }

                public function changes(Connection $db, object $calendar, ?string $token, ?int $limit): ?array
                {
                    return $this->legacy->changes($db, $calendar, $token, $limit);
                }

                public function recordChange(Connection $db, object $event, string $uri, string $kind): void
                {
                    if (!$this->isV2($db)) {
                        $this->legacy->recordChange($db, $event, $uri, $kind);

                        return;
                    }

                    $db->statement(<<<'SQL'
                        WITH bumped AS (
                            UPDATE calendar.calendars SET sync_token_seq = sync_token_seq + 1, ctag = ctag + 1
                            WHERE id = ? AND company_id = ? RETURNING id, company_id, sync_token_seq
                        )
                        INSERT INTO calendar.calendar_changes (calendar_id, company_id, sync_token_seq, object_uri, change_kind)
                        SELECT id, company_id, sync_token_seq, ?, ? FROM bumped
                        SQL, [$event->calendar_id, $event->company_id, $uri, $kind]);
                }

                public function hasActiveResourceBookings(Connection $db, object $event): bool
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->hasActiveResourceBookings($db, $event);
                    }

                    return $db->table('calendar.resource_bookings')->useWritePdo()
                        ->where(['company_id' => $event->company_id, 'event_id' => $event->id])
                        ->whereIn('status', ['held', 'confirmed'])->exists();
                }

                public function releaseEventBookings(Connection $db, object $event): void
                {
                    if (!$this->isV2($db)) {
                        $this->legacy->releaseEventBookings($db, $event);

                        return;
                    }

                    $this->stateGuard->runGuarded(
                        'calendar.resource_booking',
                        ['calendar.resource_bookings'],
                        static fn () => $db->table('calendar.resource_bookings')
                            ->where(['company_id' => $event->company_id, 'event_id' => $event->id])
                            ->whereIn('status', ['held', 'confirmed'])
                            ->update(['status' => 'released']),
                        $db,
                    );
                }

                private function isV2(Connection $db): bool
                {
                    return (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.calendar_changes') IS NOT NULL", [], false);
                }
            };
        });

        $this->app->bind(Port\CalendarSyncStore::class, static function ($app): Port\CalendarSyncStore {
            $legacy = $app->make(Repository\PgCalendarSyncRepository::class);
            $stateGuard = $app->make(StateMachineSqlGuard::class);

            return new class($legacy, $stateGuard) implements Port\CalendarSyncStore {
                public function __construct(
                    private readonly Repository\PgCalendarSyncRepository $legacy,
                    private readonly StateMachineSqlGuard $stateGuard,
                ) {}

                public function connection(Connection $db, string $id, bool $lock = false): object { return $this->legacy->connection($db, $id, $lock); }
                public function connections(Connection $db, array $calendars): array { return $this->legacy->connections($db, $calendars); }
                public function save(Connection $db, string $company, string $id, array $fields): void { $this->legacy->save($db, $company, $id, $fields); }
                public function delete(Connection $db, string $company, string $id): void { $this->legacy->delete($db, $company, $id); }
                public function lockSync(Connection $db, string $id): void { $this->legacy->lockSync($db, $id); }
                public function map(Connection $db, object $connection, string $uid): object { return $this->legacy->map($db, $connection, $uid); }
                public function mapsByHref(Connection $db, string $id): array { return $this->legacy->mapsByHref($db, $id); }
                public function updateMap(Connection $db, string $id, array $fields): void { $this->legacy->updateMap($db, $id, $fields); }
                public function checkpoint(Connection $db, string $id, ?string $cursor): void { $this->legacy->checkpoint($db, $id, $cursor); }
                public function acceptRemote(Connection $db, string $connectionId, string $eventId): void { $this->legacy->acceptRemote($db, $connectionId, $eventId); }
                public function claim(Connection $db, string $id): ?object { return $this->legacy->claim($db, $id); }
                public function finish(Connection $db, object $claim, string $status, ?string $etag, ?string $hash): void { $this->legacy->finish($db, $claim, $status, $etag, $hash); }
                public function fenceExpiredClaims(Connection $db, string $id): bool { return $this->legacy->fenceExpiredClaims($db, $id); }
                public function retryAbsentCreate(Connection $db, object $map): void { $this->legacy->retryAbsentCreate($db, $map); }
                public function uncertain(Connection $db, object $map): ?object { return $this->legacy->uncertain($db, $map); }
                public function recover(Connection $db, object $claim, bool $matched, bool $localDiffers): void { $this->legacy->recover($db, $claim, $matched, $localDiffers); }
                public function rotation(Connection $db, string $company, string $id, DateTimeImmutable $now): ?object { return $this->legacy->rotation($db, $company, $id, $now); }

                public function stage(Connection $db, object $event, string $ical, ?string $connectionId = null): void
                {
                    if (!(bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.sync_outbound_intents') IS NOT NULL", [], false)) {
                        $this->legacy->stage($db, $event, $ical, $connectionId);

                        return;
                    }

                    $this->stateGuard->runGuarded(
                        'calendar.sync_outbound_intent',
                        ['calendar.sync_outbound_intents'],
                        static fn () => $db->statement(<<<'SQL'
                            INSERT INTO calendar.sync_outbound_intents
                                (company_id, connection_id, cal_event_id, ical_data)
                            SELECT company_id, id, ?, ? FROM calendar.sync_connections
                            WHERE company_id = ? AND calendar_id = ? AND provider = 'caldav'
                                AND (?::uuid IS NULL OR id = ?::uuid)
                            ON CONFLICT (connection_id, cal_event_id) DO UPDATE SET
                                ical_data = EXCLUDED.ical_data, revision = sync_outbound_intents.revision + 1,
                                status = CASE WHEN sync_outbound_intents.status IN ('in_flight', 'reconcile', 'rebase')
                                         THEN sync_outbound_intents.status ELSE 'pending' END,
                                operation_id = CASE WHEN sync_outbound_intents.status IN ('in_flight', 'reconcile', 'rebase')
                                               THEN sync_outbound_intents.operation_id ELSE pg_catalog.uuidv7() END
                            SQL, [$event->id, $ical, $event->company_id, $event->calendar_id, $connectionId, $connectionId]),
                        $db,
                    );
                }
            };
        });

        $calendarAdapter = static function ($app): object {
            $acl = $app->make(CalendarAclResolver::class);
            $legacy = $app->make(Repository\PgCalendarRepository::class);

            return new class($acl, $legacy) implements Port\CalendarQuery, Port\CalendarDirectoryStore {
                public function __construct(
                    private readonly CalendarAclResolver $acl,
                    private readonly Repository\PgCalendarRepository $legacy,
                ) {}

                public function calendars(Connection $db, ScopeContext $scope, int $rank): array
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->calendars($db, $scope, $rank);
                    }

                    return $this->visibleCalendars($db, $scope)->orderBy('id')->limit(200)->get()
                        ->filter(fn (object $row): bool => $this->rank($row, $scope) >= $rank)->values()->all();
                }

                public function calendar(Connection $db, ScopeContext $scope, string $id, int $rank, bool $lock = false): object
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->calendar($db, $scope, $id, $rank, $lock);
                    }

                    $row = $this->visibleCalendars($db, $scope)->where('id', $id)
                        ->when($lock, static fn (Builder $query) => $query->lockForUpdate())->first();
                    if ($row === null || $this->rank($row, $scope) < $rank) {
                        throw CalendarProblems::missing();
                    }
                    $row->access_rank = $this->rank($row, $scope);

                    return $row;
                }

                public function busy(Connection $db, ScopeContext $scope, array $calendars, DateTimeImmutable $from,
                    DateTimeImmutable $until): array
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->busy($db, $scope, $calendars, $from, $until);
                    }
                    if (count($calendars) > 20 || $from >= $until || $until->getTimestamp() - $from->getTimestamp() > 62 * 86400) {
                        throw CalendarProblems::invalid();
                    }
                    $calendars = array_values(array_unique($calendars));
                    if ($calendars === []) {
                        return [];
                    }
                    $rows = $this->visibleCalendars($db, $scope)->whereIn('id', $calendars)->get();
                    if ($rows->count() !== count($calendars)) {
                        throw CalendarProblems::missing();
                    }
                    $pairs = [];
                    foreach ($rows as $row) {
                        if ($this->rank($row, $scope) < CalendarAclResolver::BUSY) {
                            throw CalendarProblems::missing();
                        }
                        $pairs[(string) $row->id] = (string) $row->company_id;
                    }
                    $result = array_fill_keys($calendars, []);
                    $placeholders = implode(', ', array_fill(0, count($pairs), '(?::uuid, ?::uuid)'));
                    $bindings = [];
                    foreach ($calendars as $calendar) {
                        if (!isset($pairs[$calendar])) {
                            throw CalendarProblems::missing();
                        }
                        $bindings[] = $pairs[$calendar];
                        $bindings[] = $calendar;
                    }
                    $bindings[] = $from->format(DATE_ATOM);
                    $bindings[] = $until->format(DATE_ATOM);
                    $instances = $db->select(<<<SQL
                        SELECT calendar_id, buffered_slot AS slot, transparency, status
                          FROM calendar.event_instances
                         WHERE (company_id, calendar_id) IN ($placeholders)
                           AND status <> 'cancelled'
                           AND transparency = 'opaque'
                           AND buffered_slot && pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)')
                        SQL, $bindings, false);
                    foreach ($instances as $instance) {
                        $calendar = (string) $instance->calendar_id;
                        if (!isset($result[$calendar])) {
                            continue;
                        }
                        unset($instance->calendar_id);
                        $result[$calendar][] = $instance;
                    }

                    return $result;
                }

                public function save(Connection $db, string $company, string $id, array $fields): void
                {
                    if (!$this->isV2($db)) {
                        $this->legacy->save($db, $company, $id, $fields);

                        return;
                    }
                    $this->saveRecord($db, 'calendar.calendars', $company, $id, $fields);
                }

                public function delete(Connection $db, string $company, string $id): void
                {
                    if (!$this->isV2($db)) {
                        $this->legacy->delete($db, $company, $id);

                        return;
                    }
                    $db->table('calendar.calendars')->where(['company_id' => $company, 'id' => $id])->delete();
                }

                public function share(Connection $db, string $company, string $id, array $share): void
                {
                    if (!$this->isV2($db)) {
                        $this->legacy->share($db, $company, $id, $share);

                        return;
                    }
                    $db->table('calendar.calendar_shares')->upsert(
                        [['company_id' => $company, 'calendar_id' => $id] + $share],
                        ['calendar_id', 'grantee_type', 'grantee_id'], ['access_level'],
                    );
                }

                public function resources(Connection $db, array $calendars): array
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->resources($db, $calendars);
                    }

                    return $db->table('calendar.resources')->useWritePdo()->whereIn('calendar_id', $calendars)
                        ->orderBy('id')->limit(200)->get()->all();
                }

                public function resource(Connection $db, string $id): object
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->resource($db, $id);
                    }

                    return $db->table('calendar.resources')->useWritePdo()->where('id', $id)->first()
                        ?? throw CalendarProblems::missing();
                }

                public function saveResource(Connection $db, string $company, string $id, array $fields): void
                {
                    if (!$this->isV2($db)) {
                        $this->legacy->saveResource($db, $company, $id, $fields);

                        return;
                    }
                    $this->saveRecord($db, 'calendar.resources', $company, $id, $fields);
                }

                public function deleteResource(Connection $db, string $company, string $id): void
                {
                    if (!$this->isV2($db)) {
                        $this->legacy->deleteResource($db, $company, $id);

                        return;
                    }
                    $db->table('calendar.resources')->where(['company_id' => $company, 'id' => $id])->delete();
                }

                private function isV2(Connection $db): bool
                {
                    return (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.calendars') IS NOT NULL", [], false);
                }

                private function saveRecord(Connection $db, string $qualifiedTable, string $company, string $id, array $fields): void
                {
                    $table = $db->table($qualifiedTable)->useWritePdo();
                    $identity = ['company_id' => $company, 'id' => $id];
                    $row = (clone $table)->where($identity);
                    if ($row->exists()) {
                        if ($fields !== []) {
                            $row->update($fields);
                        }
                    } else {
                        $table->insert($identity + $fields);
                    }
                }

                private function visibleCalendars(Connection $db, ScopeContext $scope): Builder
                {
                    $departments = $db->table('org.org_department_members as member')
                        ->join('org.org_departments as department', static fn ($join) => $join
                            ->on('department.company_id', 'member.company_id')->on('department.id', 'member.department_id'))
                        ->whereColumn('member.company_id', 'share.company_id')->whereColumn('member.department_id', 'share.grantee_id')
                        ->where('member.user_id', $scope->actorId)->whereNull('department.deleted_at');
                    $groups = $db->table('access.acc_node_ancestors as membership')
                        ->whereColumn('membership.company_id', 'share.company_id')->whereColumn('membership.ancestor_id', 'share.grantee_id')
                        ->where(['membership.resource_type' => 'group_membership', 'membership.descendant_id' => $scope->actorId,
                            'membership.depth' => 1]);
                    $shares = $db->table('calendar.calendar_shares as share')->selectRaw('max(share.access_rank)')
                        ->whereColumn('share.company_id', 'calendars.company_id')->whereColumn('share.calendar_id', 'calendars.id')
                        ->where(static fn (Builder $query) => $query
                            ->where(['share.grantee_type' => 'user', 'share.grantee_id' => $scope->actorId])
                            ->orWhere(static fn (Builder $department) => $department->where('share.grantee_type', 'department')->whereExists($departments))
                            ->orWhere(static fn (Builder $group) => $group->where('share.grantee_type', 'group')->whereExists($groups)));

                    return $db->table('calendar.calendars')->useWritePdo()->select('calendars.*')->selectSub($shares, 'share_rank');
                }

                private function rank(object $row, ScopeContext $scope): int
                {
                    return $this->acl->rank($row, $scope->actorId ?? '', $scope->scopeId ?? '', (int) $row->share_rank);
                }
            };
        };

        $this->app->bind(Port\CalendarQuery::class, $calendarAdapter);
        $this->app->bind(Port\CalendarDirectoryStore::class, $calendarAdapter);
        $this->app->bind(Port\ResourceBooking::class, static function ($app): Port\ResourceBooking {
            $legacy = $app->make(Repository\PgResourceBookingRepository::class);
            $stateGuard = $app->make(StateMachineSqlGuard::class);

            return new class($legacy, $stateGuard) implements Port\ResourceBooking {
                public function __construct(
                    private readonly Repository\PgResourceBookingRepository $legacy,
                    private readonly StateMachineSqlGuard $stateGuard,
                ) {}

                public function book(Connection $db, string $company, string $actor, string $resource, ?string $event,
                    DateTimeImmutable $from, DateTimeImmutable $until, string $key, ?DateTimeImmutable $heldUntil): array
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->book($db, $company, $actor, $resource, $event, $from, $until, $key, $heldUntil);
                    }

                    $existing = $db->table('calendar.resource_bookings')->useWritePdo()
                        ->where(['company_id' => $company, 'booked_by' => $actor, 'idempotency_key' => $key])
                        ->first(['id', 'resource_id', 'event_id', 'status', 'held_until', $db->raw('lower(slot) AS starts_at'),
                            $db->raw('upper(slot) AS ends_at')]);
                    if ($existing !== null) {
                        return $this->replay($existing, $resource, $event, $from, $until);
                    }

                    $this->stateGuard->runGuarded(
                        'calendar.resource_booking',
                        ['calendar.resource_bookings'],
                        static fn () => $db->table('calendar.resource_bookings')->where(['company_id' => $company, 'resource_id' => $resource, 'status' => 'held'])
                            ->whereRaw('held_until <= pg_catalog.clock_timestamp()')
                            ->whereRaw("slot && pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)')", [$from->format(DATE_ATOM), $until->format(DATE_ATOM)])
                            ->update(['status' => 'expired']),
                        $db,
                    );
                    $row = $db->selectOne(<<<'SQL'
                        INSERT INTO calendar.resource_bookings
                            (company_id, resource_id, booked_by, event_id, slot, status, held_until, idempotency_key)
                        VALUES (?, ?, ?, ?, pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)'), ?, ?, ?)
                        ON CONFLICT (company_id, booked_by, idempotency_key) DO SELECT FOR UPDATE
                        RETURNING id, resource_id, event_id, lower(slot) AS starts_at, upper(slot) AS ends_at, status, held_until
                        SQL, [
                            $company, $resource, $actor, $event, $from->format(DATE_ATOM), $until->format(DATE_ATOM),
                            $heldUntil === null ? 'confirmed' : 'held', $heldUntil?->format(DATE_ATOM), $key,
                        ], false);

                    return $this->replay($row, $resource, $event, $from, $until);
                }

                public function release(Connection $db, string $company, string $actor, string $id): bool
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->release($db, $company, $actor, $id);
                    }

                    return $this->stateGuard->runGuarded(
                        'calendar.resource_booking',
                        ['calendar.resource_bookings'],
                        static fn (): bool => $db->table('calendar.resource_bookings')->where(['company_id' => $company, 'id' => $id, 'booked_by' => $actor])
                            ->whereIn('status', ['held', 'confirmed', 'released'])->update(['status' => 'released']) === 1,
                        $db,
                    );
                }

                public function expire(Connection $db, string $company, string $id): bool
                {
                    if (!$this->isV2($db)) {
                        return $this->legacy->expire($db, $company, $id);
                    }

                    return $this->stateGuard->runGuarded(
                        'calendar.resource_booking',
                        ['calendar.resource_bookings'],
                        static fn (): bool => $db->table('calendar.resource_bookings')->where(['company_id' => $company, 'id' => $id, 'status' => 'held'])
                            ->whereRaw('held_until <= pg_catalog.clock_timestamp()')->update(['status' => 'expired']) === 1,
                        $db,
                    );
                }

                private function isV2(Connection $db): bool
                {
                    return (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.resource_bookings') IS NOT NULL", [], false);
                }

                private function replay(object $row, string $resource, ?string $event, DateTimeImmutable $from, DateTimeImmutable $until): array
                {
                    if ($row->resource_id !== $resource || $row->event_id !== $event
                        || new DateTimeImmutable($row->starts_at) != $from || new DateTimeImmutable($row->ends_at) != $until) {
                        throw CalendarProblems::fromCode('idempotency_payload_mismatch', 409, 'The booking key is already in use.');
                    }

                    return (array) $row;
                }
            };
        });

        foreach (CalendarWakeupHandlers::kinds() as $kind) {
            $id = CalendarWakeupHandlers::class.':'.$kind->value;
            $this->app->bind($id, static fn ($app) => $app->makeWith(CalendarWakeupHandlers::class, ['kind' => $kind]));
            $this->app->tag($id, 'crm.tasks.wakeup_handlers');
        }
        $this->app->singleton(BookResourceHandler::class);
        if (class_exists(OperationReceiptStore::class) && !$this->app->bound(OperationReceiptStore::class)) {
            $this->app->singleton(OperationReceiptStore::class);
        }
        $this->app->singleton(Repository\ManagePersonalReminderRepository::class);
        $this->app->singleton(ManagePersonalReminderAction::class);
        $this->app->singleton(ListPersonalRemindersQuery::class);
    }

    public function boot(TenantSqlGuard $guard): void
    {
        foreach ([
            'cal_calendars', 'cal_calendar_shares', 'cal_events', 'cal_event_overrides', 'cal_event_instances',
            'cal_attendees', 'cal_reminders', 'cal_resources', 'cal_resource_bookings', 'cal_sync_connections',
            'cal_sync_event_map', 'cal_booking_types', 'cal_calendar_changes', 'cal_sync_outbound_intents',
            'cal_booking_consents', 'cal_booking_holds',
        ] as $table) {
            $guard->register('tenant', 'office_ops', $table, 'company_id');
        }
        foreach ([
            'calendars', 'calendar_shares', 'events', 'event_overrides', 'event_instances',
            'attendees', 'reminders', 'personal_reminders', 'resources', 'resource_bookings',
            'sync_connections', 'sync_event_map', 'booking_types', 'calendar_changes',
            'sync_outbound_intents', 'booking_consents', 'booking_holds',
            'sync_changelog', 'work_calendars', 'work_calendar_exceptions',
        ] as $table) {
            $guard->register('tenant', 'calendar', $table, 'company_id');
        }
        $guard->register('tenant', 'tasks', 'wakeups', 'company_id');
        $this->loadRoutesFrom(__DIR__.'/../Presentation/Http/Routes/api.php');
    }
}
