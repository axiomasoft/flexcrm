<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Application\Services\EchoLoopSuppressionService;
use FlexCrm\Modules\Calendar\Application\Services\ValarmWakeupBridgeService;
use FlexCrm\Modules\Calendar\Domain\Contracts\EventRepository;
use FlexCrm\Modules\Calendar\Domain\Contracts\MeetingPair;
use FlexCrm\Modules\Calendar\Domain\Entities\CalendarEvent;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\TimeSlotRange;
use FlexCrm\Modules\Calendar\Infrastructure\Outbox\CalendarOutboxPublisher;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class RescheduleCalendarEventInput
{
    public function __construct(
        #[FromRoute('eventId')]
        public string $eventId,
        public int $expectedVersion,
        public string $startsAtIso8601,
        public string $endsAtIso8601,
        public ?string $timezone = null,
    ) {}
}

final readonly class RescheduleCalendarEventOutput
{
    public function __construct(
        public string $eventId,
        public int $icalSequence,
        public string $originMutationHash,
        public int $version,
    ) {}
}

#[Operation(
    id: 'calendar.events.reschedule',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Reschedule a calendar event under OCC and bump ical_sequence',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/events/{eventId}/reschedule')]
#[ExposeWire(path: '/internal/v1/calendar/events/reschedule', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'calendar_reschedule_event',
    description: 'Reschedule an existing calendar event using OCC expectedVersion.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.event.edit', resourceParam: 'eventId')]
final readonly class RescheduleCalendarEventAction
{
    public function __construct(
        private EventRepository $events,
        private MeetingPair $meetingPair,
        private ?ValarmWakeupBridgeService $valarms = null,
        private ?CalendarOutboxPublisher $outbox = null,
        private EchoLoopSuppressionService $echoGuard = new EchoLoopSuppressionService(),
    ) {}

    #[\NoDiscard]
    public function execute(RescheduleCalendarEventInput $in, OperationContext $ctx): RescheduleCalendarEventOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Rescheduling an event requires an active company.',
        );

        $existing = $this->events->findById($companyId, strtolower(trim($in->eventId)), forUpdate: true)
            ?? throw CalendarProblems::eventNotFound();

        if ($existing->version !== $in->expectedVersion) {
            throw CalendarProblems::fromCode(
                'calendar.version_conflict',
                409,
                sprintf('Event "%s" version conflict.', $existing->id),
            );
        }

        $slot = TimeSlotRange::fromIso8601($in->startsAtIso8601, $in->endsAtIso8601);
        $nextSeq = $existing->icalSequence + 1;
        $hash = $this->echoGuard->computeMutationHash([
            'event_id' => $existing->id,
            'starts_at_utc' => $slot->startsAtUtc->format(\DateTimeInterface::ATOM),
            'ends_at_utc' => $slot->endsAtUtc->format(\DateTimeInterface::ATOM),
            'ical_sequence' => $nextSeq,
        ]);

        $updated = new CalendarEvent(
            id: $existing->id,
            companyId: $existing->companyId,
            calendarId: $existing->calendarId,
            icalUid: $existing->icalUid,
            title: $existing->title,
            description: $existing->description,
            startsAtUtc: $slot->startsAtUtc,
            endsAtUtc: $slot->endsAtUtc,
            timezone: $in->timezone ?? $existing->timezone,
            status: $existing->status,
            transparency: $existing->transparency,
            visibility: $existing->visibility,
            rrule: $existing->rrule,
            icalSequence: $nextSeq,
            originMutationHash: $hash,
            subjectRef: $existing->subjectRef,
            attendees: $existing->attendees,
            valarmOffsetMinutes: $existing->valarmOffsetMinutes,
            version: $existing->version,
        );

        $saved = $this->events->updateWithOcc($updated, $in->expectedVersion);
        $this->valarms?->cancelAlarmsForEvent($companyId, $saved->id);
        $scheduledReminders = $this->valarms !== null
            ? $this->valarms->scheduleAlarmsForEvent($saved, $slot->startsAtUtc->modify('-30 days'))
            : [];
        $this->meetingPair->publishMeetingChanged($saved, 'rescheduled', $ctx);
        $this->outbox?->publish('calendar.event.rescheduled.v1', $saved->id, [
            'event_id' => $saved->id,
            'version' => $saved->version,
            'scheduled_reminders' => $scheduledReminders,
        ], $ctx);

        return new RescheduleCalendarEventOutput(
            eventId: $saved->id,
            icalSequence: $saved->icalSequence,
            originMutationHash: $hash,
            version: $saved->version,
        );
    }
}
