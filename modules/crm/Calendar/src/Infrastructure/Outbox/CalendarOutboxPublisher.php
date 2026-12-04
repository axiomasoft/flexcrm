<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Outbox;

use Closure;
use FlexCrm\Modules\Calendar\Domain\Contracts\MeetingPair;
use FlexCrm\Modules\Calendar\Domain\Entities\CalendarEvent;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * S04-compliant Outbox publisher for `Calendar` (`0` direct HTTP calls inside PostgreSQL TX).
 * Publishes `CalendarMeetingChanged` with `subject_ref` and canonical `calendar.*` lifecycle events.
 */
final readonly class CalendarOutboxPublisher implements MeetingPair
{
    /**
     * @var list<array{event_type: string, aggregate_id: string, payload: array<string, mixed>}>
     */
    private array $recorded;

    /**
     * @param (Closure(string, string, array<string, mixed>, OperationContext): void)|null $sink
     */
    public function __construct(
        private ?Closure $sink = null,
    ) {
        $this->recorded = [];
    }

    public function publishMeetingChanged(
        CalendarEvent $event,
        string $changeKind,
        OperationContext $ctx,
    ): void {
        if ($event->subjectRef === null || $event->subjectRef === '') {
            return;
        }

        $this->publish('CalendarMeetingChanged', $event->id, [
            'event_id' => $event->id,
            'calendar_id' => $event->calendarId,
            'subject_ref' => $event->subjectRef,
            'change_kind' => $changeKind,
            'title' => $event->title,
            'starts_at_utc' => $event->startsAtUtc->format(\DateTimeInterface::ATOM),
            'ends_at_utc' => $event->endsAtUtc->format(\DateTimeInterface::ATOM),
            'status' => $event->status,
            'ical_sequence' => $event->icalSequence,
            'origin_mutation_hash' => $event->originMutationHash,
        ], $ctx);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function publish(string $eventType, string $aggregateId, array $payload, OperationContext $ctx): void
    {
        if ($this->sink !== null) {
            ($this->sink)($eventType, $aggregateId, $payload, $ctx);
        }
    }
}
