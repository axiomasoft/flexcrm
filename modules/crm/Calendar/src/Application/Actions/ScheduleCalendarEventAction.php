<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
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
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ScheduleCalendarEventInput
{
    /**
     * @param list<string> $internalUserIds
     * @param list<string> $externalAttendeeEmails
     * @param list<int> $valarmOffsetMinutes
     */
    public function __construct(
        public string $calendarId,
        public string $title,
        public string $startsAtIso8601,
        public string $endsAtIso8601,
        public string $timezone = 'Europe/Moscow',
        public ?string $description = null,
        public ?string $rrule = null,
        public ?string $subjectRef = null,
        public array $internalUserIds = [],
        public array $externalAttendeeEmails = [],
        public array $valarmOffsetMinutes = [15],
        public string $visibility = 'default',
        public string $transparency = 'opaque',
    ) {}
}

final readonly class ScheduleCalendarEventOutput
{
    public function __construct(
        public string $eventId,
        public string $calendarId,
        public string $icalUid,
        public string $originMutationHash,
        public int $icalSequence,
        public int $scheduledRemindersCount,
        public int $version,
    ) {}
}

#[Operation(
    id: 'calendar.events.schedule',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Schedule a calendar event with optional CRM subject_ref pairing and VALARM wakeups',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/events', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/calendar/events/schedule', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'calendar_schedule_event',
    description: 'Schedule a calendar event (external invites via MCP require HITL confirmation).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.event.create')]
final readonly class ScheduleCalendarEventAction
{
    public function __construct(
        private EventRepository $events,
        private MeetingPair $meetingPair,
        private ?ValarmWakeupBridgeService $valarms = null,
        private ?CalendarOutboxPublisher $outbox = null,
        private EchoLoopSuppressionService $echoGuard = new EchoLoopSuppressionService(),
    ) {}

    #[\NoDiscard]
    public function execute(ScheduleCalendarEventInput $in, OperationContext $ctx): ScheduleCalendarEventOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Scheduling a calendar event requires an active company.',
        );

        if (trim($in->title) === '') {
            throw CalendarProblems::invalid('Event title must not be empty.');
        }

        if ($in->externalAttendeeEmails !== []
            && $ctx->channel === 'mcp'
            && ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:'))
        ) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'calendar.confirmation_required',
                detail: 'Scheduling external attendee invites via MCP requires HITL confirmation (at1:).',
                httpStatusOverride: 428,
            );
        }

        $slot = TimeSlotRange::fromIso8601($in->startsAtIso8601, $in->endsAtIso8601);
        $eventId = UuidV7::generate();
        $icalUid = $eventId.'@flexcrm.local';

        $attendees = [];
        foreach ($in->internalUserIds as $userId) {
            $attendees[] = ['type' => 'user', 'user_id' => strtolower(trim($userId)), 'partstat' => 'needs_action'];
        }
        foreach ($in->externalAttendeeEmails as $email) {
            $attendees[] = ['type' => 'external', 'email' => strtolower(trim($email)), 'partstat' => 'needs_action'];
        }

        $mutationHash = $this->echoGuard->computeMutationHash([
            'calendar_id' => $in->calendarId,
            'title' => trim($in->title),
            'starts_at_utc' => $slot->startsAtUtc->format(\DateTimeInterface::ATOM),
            'ends_at_utc' => $slot->endsAtUtc->format(\DateTimeInterface::ATOM),
            'ical_sequence' => 0,
        ]);

        $event = new CalendarEvent(
            id: $eventId,
            companyId: $companyId,
            calendarId: strtolower(trim($in->calendarId)),
            icalUid: $icalUid,
            title: trim($in->title),
            description: $in->description,
            startsAtUtc: $slot->startsAtUtc,
            endsAtUtc: $slot->endsAtUtc,
            timezone: $in->timezone,
            status: 'confirmed',
            transparency: $in->transparency,
            visibility: $in->visibility,
            rrule: $in->rrule,
            icalSequence: 0,
            originMutationHash: $mutationHash,
            subjectRef: $in->subjectRef,
            attendees: $attendees,
            valarmOffsetMinutes: $in->valarmOffsetMinutes,
            version: 1,
        );

        $saved = $this->events->create($event);

        // S04: 0 network I/O inside DB TX — pair CRM activity & publish lifecycle via Outbox
        $this->meetingPair->publishMeetingChanged($saved, 'created', $ctx);
        $this->outbox?->publish('calendar.event.scheduled.v1', $saved->id, [
            'event_id' => $saved->id,
            'calendar_id' => $saved->calendarId,
            'subject_ref' => $saved->subjectRef,
        ], $ctx);

        $scheduledReminders = $this->valarms !== null
            ? count($this->valarms->scheduleAlarmsForEvent($saved, $slot->startsAtUtc->modify('-30 days')))
            : 0;

        return new ScheduleCalendarEventOutput(
            eventId: $saved->id,
            calendarId: $saved->calendarId,
            icalUid: $saved->icalUid,
            originMutationHash: $mutationHash,
            icalSequence: $saved->icalSequence,
            scheduledRemindersCount: $scheduledReminders,
            version: $saved->version,
        );
    }
}
