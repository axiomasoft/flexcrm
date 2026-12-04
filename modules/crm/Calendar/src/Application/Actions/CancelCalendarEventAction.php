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

final readonly class CancelCalendarEventInput
{
    public function __construct(
        #[FromRoute('eventId')]
        public string $eventId,
        public int $expectedVersion,
        public ?string $reason = null,
    ) {}
}

final readonly class CancelCalendarEventOutput
{
    public function __construct(
        public string $eventId,
        public string $status,
        public int $version,
    ) {}
}

#[Operation(
    id: 'calendar.events.cancel',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Cancel a calendar event under ConfirmationGate HITL and cancel its VALARM wakeups',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/events/{eventId}/cancel')]
#[ExposeWire(path: '/internal/v1/calendar/events/cancel', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'calendar_cancel_event',
    description: 'Cancel a calendar event (destructive; requires at1: ConfirmationGate HITL ticket).',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.event.cancel', resourceParam: 'eventId')]
final readonly class CancelCalendarEventAction
{
    public function __construct(
        private EventRepository $events,
        private MeetingPair $meetingPair,
        private ?ValarmWakeupBridgeService $valarms = null,
        private ?CalendarOutboxPublisher $outbox = null,
        private EchoLoopSuppressionService $echoGuard = new EchoLoopSuppressionService(),
    ) {}

    #[\NoDiscard]
    public function execute(CancelCalendarEventInput $in, OperationContext $ctx): CancelCalendarEventOutput
    {
        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'calendar.confirmation_required',
                detail: 'Cancelling a calendar event requires a ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Cancelling an event requires an active company.',
        );

        $existing = $this->events->findById($companyId, strtolower(trim($in->eventId)), forUpdate: true)
            ?? throw CalendarProblems::eventNotFound();

        $nextSeq = $existing->icalSequence + 1;
        $hash = $this->echoGuard->computeMutationHash([
            'event_id' => $existing->id,
            'status' => 'cancelled',
            'ical_sequence' => $nextSeq,
        ]);

        $cancelled = new CalendarEvent(
            id: $existing->id,
            companyId: $existing->companyId,
            calendarId: $existing->calendarId,
            icalUid: $existing->icalUid,
            title: $existing->title,
            description: $existing->description,
            startsAtUtc: $existing->startsAtUtc,
            endsAtUtc: $existing->endsAtUtc,
            timezone: $existing->timezone,
            status: 'cancelled',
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

        $saved = $this->events->updateWithOcc($cancelled, $in->expectedVersion);
        $this->valarms?->cancelAlarmsForEvent($companyId, $saved->id);
        $this->meetingPair->publishMeetingChanged($saved, 'cancelled', $ctx);
        $this->outbox?->publish('calendar.event.cancelled.v1', $saved->id, [
            'event_id' => $saved->id,
            'reason' => $in->reason,
        ], $ctx);

        return new CancelCalendarEventOutput(
            eventId: $saved->id,
            status: $saved->status,
            version: $saved->version,
        );
    }
}
