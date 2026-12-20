<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Calendar\Contracts\CalendarDirectoryStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarQuery;
use FlexCrm\Modules\Calendar\Contracts\ResourceBooking;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\ResourceBookingConflictMapper;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use LogicException;

final readonly class BookResourceHandler
{
    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $access,
        private CalendarQuery $calendars,
        private CalendarDirectoryStore $directory,
        private CalendarEventStore $events,
        private ResourceBooking $bookings,
        private CalendarWakeupScheduler $wakeups,
        private ResourceBookingConflictMapper $errors,
        private ?StateMachineSqlGuard $stateGuard = null,
    ) {}

    public function book(array $input, string $key): array
    {
        $this->assertSingle($input);
        $authorization = $this->access->prepare('cal.resource.manage', array_keys($input), 'calendar.resource_booking', $input);
        try {
            return $this->access->execute($authorization, function (Connection $db) use ($input, $key): array {
                $scope = $this->database->scope();
                $company = $scope->scopeId ?? throw CalendarProblems::denied();
                $actor = $scope->actorId ?? throw CalendarProblems::denied();
                $resource = $this->directory->resource($db, $input['resource_id']);
                $this->calendars->calendar($db, $scope, $resource->calendar_id, CalendarAclResolver::BUSY);
                if ($resource->company_id !== $company) {
                    throw CalendarProblems::missing();
                }
                $event = isset($input['event_id']) ? $this->events->event($db, $input['event_id'], true) : null;
                if ($event !== null) {
                    $this->calendars->calendar($db, $scope, $event->calendar_id, CalendarAclResolver::EDIT);
                    $this->assertSingle(['rrule' => $event->rrule]);
                }
                $from = new DateTimeImmutable($input['starts_at']);
                $until = new DateTimeImmutable($input['ends_at']);
                $now = new DateTimeImmutable();
                if ($from >= $until || $until > $now->modify('+'.$resource->booking_window_days.' days')) {
                    throw CalendarProblems::invalid('Invalid resource booking window.');
                }
                $held = isset($input['hold_seconds']) ? $now->modify('+'.$input['hold_seconds'].' seconds') : null;
                $booking = $this->bookings->book($db, $company, $actor, $resource->id, $event?->id, $from, $until, $key, $held);
                if ($booking['status'] === 'held') {
                    $this->wakeups->resourceHold($db, $company, $booking['id'], new DateTimeImmutable($booking['held_until']));
                }

                return $booking;
            });
        } catch (QueryException $error) {
            $this->errors->map($error);
        }
    }

    public function release(string $id): void
    {
        $authorization = $this->access->prepare('cal.resource.manage', [], 'calendar.resource_booking');
        $this->access->execute($authorization, function (Connection $db) use ($id): void {
            $scope = $this->database->scope();
            if (!$this->bookings->release($db, $scope->scopeId ?? throw CalendarProblems::denied(),
                $scope->actorId ?? throw CalendarProblems::denied(), $id)) {
                throw CalendarProblems::missing();
            }
        });
    }

    /**
     * Reserve a non-recurring resource inside an existing Calendar write transaction.
     * Any 409 overlap conflict or 404 visibility failure aborts the caller's transaction
     * so no orphan event is left behind.
     *
     * @return array<string, mixed>
     */
    public function bookInTransaction(
        Connection $db,
        ScopeContext $scope,
        string $resourceId,
        string $eventId,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
        string $key,
        ?string $rrule = null,
    ): array {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('bookInTransaction requires an active Calendar transaction.');
        }
        $this->assertSingle(['rrule' => $rrule]);

        $company = $scope->scopeId ?? throw CalendarProblems::denied();
        $actor = $scope->actorId ?? throw CalendarProblems::denied();
        $resource = $this->directory->resource($db, $resourceId);
        if ($resource->company_id !== $company) {
            throw CalendarProblems::missing();
        }
        $this->calendars->calendar($db, $scope, $resource->calendar_id, CalendarAclResolver::BUSY);

        $now = new DateTimeImmutable();
        if ($from >= $until || $until > $now->modify('+'.$resource->booking_window_days.' days')) {
            throw CalendarProblems::invalid('Invalid resource booking window.');
        }

        try {
            return $this->bookings->book($db, $company, $actor, $resource->id, $eventId, $from, $until, $key, null);
        } catch (QueryException $error) {
            $this->errors->map($error);
        }
    }

    /**
     * Atomically release any active bookings for an event and optionally book a replacement
     * resource/slot inside the same Calendar write transaction. On conflict, the entire
     * transaction rolls back, preserving the old event and its old booking.
     *
     * @return array<string, mixed>|null
     */
    public function replaceBookingInTransaction(
        Connection $db,
        ScopeContext $scope,
        ?string $resourceId,
        string $eventId,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
        string $key,
        ?string $rrule = null,
    ): ?array {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('replaceBookingInTransaction requires an active Calendar transaction.');
        }
        $company = $scope->scopeId ?? throw CalendarProblems::denied();

        $bookingsTable = (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.resource_bookings') IS NOT NULL", [], false)
            ? 'calendar.resource_bookings'
            : 'office_ops.cal_resource_bookings';

        $release = static fn (): int => $db->table($bookingsTable)
            ->where(['company_id' => $company, 'event_id' => $eventId])
            ->whereIn('status', ['held', 'confirmed'])
            ->update(['status' => 'released']);
        if ($this->stateGuard !== null) {
            $this->stateGuard->runGuarded('calendar.resource_booking', [$bookingsTable], $release, $db);
        } else {
            $release();
        }

        if ($resourceId === null) {
            return null;
        }

        return $this->bookInTransaction($db, $scope, $resourceId, $eventId, $from, $until, $key, $rrule);
    }

    public function assertSingle(array $input): void
    {
        if (isset($input['rrule']) || ($input['recurring'] ?? false)) {
            throw CalendarProblems::fromCode('cal.resource.recurring_not_supported_v1', 422, 'Recurring resource bookings are unavailable.');
        }
    }
}
