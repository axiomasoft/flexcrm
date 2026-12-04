<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\CalendarRepository;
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

final readonly class ShareCalendarInput
{
    public function __construct(
        #[FromRoute('calendarId')]
        public string $calendarId,
        public string $granteeType,
        public string $granteeId,
        public string $accessLevel,
    ) {}
}

final readonly class ShareCalendarOutput
{
    public function __construct(
        public string $calendarId,
        public string $granteeType,
        public string $granteeId,
        public string $accessLevel,
    ) {}
}

#[Operation(
    id: 'calendar.calendars.share',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Grant or update ACL share permission on a calendar under HITL confirmation gate',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/calendars/{calendarId}/share')]
#[ExposeWire(path: '/internal/v1/calendar/calendars/share', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'calendar_share_calendar',
    description: 'Share a calendar with a user, department, or group (requires at1: ConfirmationGate ticket).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.calendar.share', resourceParam: 'calendarId')]
final readonly class ShareCalendarAction
{
    public function __construct(
        private CalendarRepository $calendars,
        private ?CalendarOutboxPublisher $outbox = null,
    ) {}

    #[\NoDiscard]
    public function execute(ShareCalendarInput $in, OperationContext $ctx): ShareCalendarOutput
    {
        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'calendar.confirmation_required',
                detail: 'Sharing a calendar requires a ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Sharing a calendar requires an active company.',
        );

        $granteeType = strtolower(trim($in->granteeType));
        $accessLevel = strtolower(trim($in->accessLevel));
        if (! in_array($granteeType, ['user', 'department', 'group'], true)) {
            throw CalendarProblems::invalid('granteeType must be user|department|group.');
        }
        if (! in_array($accessLevel, ['view_busy', 'view', 'edit'], true)) {
            throw CalendarProblems::invalid('accessLevel must be view_busy|view|edit.');
        }

        $calendarId = strtolower(trim($in->calendarId));
        $calendar = $this->calendars->findById($companyId, $calendarId)
            ?? throw CalendarProblems::fromCode('calendar_not_found', 404, 'Calendar was not found.');

        $granteeId = strtolower(trim($in->granteeId));
        $this->calendars->upsertShare($companyId, $calendar->id, $granteeType, $granteeId, $accessLevel);

        $this->outbox?->publish('calendar.calendar.shared.v1', $calendar->id, [
            'calendar_id' => $calendar->id,
            'grantee_type' => $granteeType,
            'grantee_id' => $granteeId,
            'access_level' => $accessLevel,
        ], $ctx);

        return new ShareCalendarOutput(
            calendarId: $calendar->id,
            granteeType: $granteeType,
            granteeId: $granteeId,
            accessLevel: $accessLevel,
        );
    }
}
