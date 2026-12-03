<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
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

    public function assertSingle(array $input): void
    {
        if (isset($input['rrule']) || ($input['recurring'] ?? false)) {
            throw CalendarProblems::fromCode('cal.resource.recurring_not_supported_v1', 422, 'Recurring resource bookings are unavailable.');
        }
    }
}
