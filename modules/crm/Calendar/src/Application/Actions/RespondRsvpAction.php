<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Application\Services\EchoLoopSuppressionService;
use FlexCrm\Modules\Calendar\Domain\Contracts\EventRepository;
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

final readonly class RespondRsvpInput
{
    public function __construct(
        #[FromRoute('eventId')]
        public string $eventId,
        public string $partstat,
        public int $expectedVersion,
    ) {}
}

final readonly class RespondRsvpOutput
{
    public function __construct(
        public string $eventId,
        public string $partstat,
        public int $version,
    ) {}
}

#[Operation(
    id: 'calendar.events.respond_rsvp',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Respond to an event invitation with accepted, declined, or tentative status',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/events/{eventId}/rsvp')]
#[ExposeWire(path: '/internal/v1/calendar/events/respond-rsvp', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'calendar_respond_rsvp',
    description: 'Set attendee RSVP status (accepted, declined, tentative) on an event.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.event.respond', resourceParam: 'eventId')]
final readonly class RespondRsvpAction
{
    public function __construct(
        private EventRepository $events,
        private ?CalendarOutboxPublisher $outbox = null,
        private EchoLoopSuppressionService $echoGuard = new EchoLoopSuppressionService(),
    ) {}

    #[\NoDiscard]
    public function execute(RespondRsvpInput $in, OperationContext $ctx): RespondRsvpOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'RSVP requires an active company.',
        );

        $partstat = strtolower(trim($in->partstat));
        if (! in_array($partstat, ['accepted', 'declined', 'tentative', 'needs_action'], true)) {
            throw CalendarProblems::invalid('Invalid RSVP partstat; expected accepted|declined|tentative|needs_action.');
        }

        $existing = $this->events->findById($companyId, strtolower(trim($in->eventId)), forUpdate: true)
            ?? throw CalendarProblems::eventNotFound();

        $actorId = $ctx->actorUserId->value;
        $updatedAttendees = [];
        $matched = false;
        foreach ($existing->attendees as $attendee) {
            if (($attendee['user_id'] ?? null) === $actorId) {
                $attendee['partstat'] = $partstat;
                $matched = true;
            }
            $updatedAttendees[] = $attendee;
        }
        if (! $matched) {
            $updatedAttendees[] = ['type' => 'user', 'user_id' => $actorId, 'partstat' => $partstat];
        }

        $nextSeq = $existing->icalSequence + 1;
        $hash = $this->echoGuard->computeMutationHash([
            'event_id' => $existing->id,
            'actor_id' => $actorId,
            'partstat' => $partstat,
            'ical_sequence' => $nextSeq,
        ]);

        $updated = new CalendarEvent(
            id: $existing->id,
            companyId: $existing->companyId,
            calendarId: $existing->calendarId,
            icalUid: $existing->icalUid,
            title: $existing->title,
            description: $existing->description,
            startsAtUtc: $existing->startsAtUtc,
            endsAtUtc: $existing->endsAtUtc,
            timezone: $existing->timezone,
            status: $existing->status,
            transparency: $existing->transparency,
            visibility: $existing->visibility,
            rrule: $existing->rrule,
            icalSequence: $nextSeq,
            originMutationHash: $hash,
            subjectRef: $existing->subjectRef,
            attendees: $updatedAttendees,
            valarmOffsetMinutes: $existing->valarmOffsetMinutes,
            version: $existing->version,
        );

        $saved = $this->events->updateWithOcc($updated, $in->expectedVersion);
        $this->outbox?->publish('calendar.rsvp.updated.v1', $saved->id, [
            'event_id' => $saved->id,
            'partstat' => $partstat,
        ], $ctx);

        return new RespondRsvpOutput(
            eventId: $saved->id,
            partstat: $partstat,
            version: $saved->version,
        );
    }
}
