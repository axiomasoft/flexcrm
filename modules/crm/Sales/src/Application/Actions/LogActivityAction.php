<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\TimelineRepository;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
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

final readonly class LogActivityInput
{
    public function __construct(
        public string $entityType,
        public string $entityId,
        public string $activityKind,
        public string $subject,
        public string $visibilityScope = 'internal_team',
        public ?string $dueAt = null,
        public string $payloadJson = '{}',
    ) {}
}

final readonly class LogActivityOutput
{
    public function __construct(
        public string $activityId,
        public string $timelineEntryId,
        public string $entityType,
        public string $entityId,
        public string $occurredAt,
    ) {}
}

#[Operation(
    id: 'sales.activities.log',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Log a Sales activity and write its corresponding monthly-partitioned timeline entry.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/activities', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/sales/activities/log', allowedCallers: ['crm', 'ai', 'messenger'], mutation: true)]
#[ExposeMcp(
    name: 'sales_log_activity',
    description: 'Log a Sales activity (call, meeting, note, task) and record a timeline entry.',
)]
#[RequiresPermission(permissionKey: 'sales.entity.edit', resourceParam: 'entityId')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class LogActivityAction
{
    public function __construct(
        private TimelineRepository $timeline,
    ) {}

    #[\NoDiscard]
    public function execute(LogActivityInput $input, OperationContext $ctx): LogActivityOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Logging an activity requires an active company scope.',
        );

        if (trim($input->subject) === '' || trim($input->activityKind) === '') {
            throw SalesProblems::invalidInput('activityKind and subject must not be empty.');
        }

        $decodedPayload = json_decode($input->payloadJson, true);
        if (! is_array($decodedPayload)) {
            throw SalesProblems::invalidInput('payloadJson must decode to a JSON object.');
        }

        $occurredAt = gmdate('Y-m-d\TH:i:s\Z');
        $activityRow = $this->timeline->recordActivity([
            'id' => UuidV7::generate(),
            'company_id' => $companyId,
            'entity_type' => $input->entityType,
            'entity_id' => $input->entityId,
            'actor_id' => $ctx->actorUserId->value,
            'activity_kind' => trim($input->activityKind),
            'subject' => trim($input->subject),
            'due_at' => $input->dueAt,
            'payload' => $decodedPayload,
            'created_at' => $occurredAt,
        ]);

        $entryRow = $this->timeline->appendEntry([
            'id' => UuidV7::generate(),
            'company_id' => $companyId,
            'entity_type' => $input->entityType,
            'entity_id' => $input->entityId,
            'actor_id' => $ctx->actorUserId->value,
            'entry_kind' => 'activity.'.trim($input->activityKind),
            'visibility_scope' => $input->visibilityScope,
            'dept_path' => $ctx->orgScopeLtree ?? 'root',
            'payload_json' => [
                'activity_id' => (string) $activityRow['id'],
                'subject' => trim($input->subject),
                'details' => $decodedPayload,
            ],
            'occurred_at' => $occurredAt,
        ]);

        return new LogActivityOutput(
            activityId: (string) $activityRow['id'],
            timelineEntryId: (string) $entryRow['id'],
            entityType: $input->entityType,
            entityId: $input->entityId,
            occurredAt: (string) ($entryRow['occurred_at'] ?? $occurredAt),
        );
    }
}
