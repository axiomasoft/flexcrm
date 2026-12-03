<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'projects.projects.transition_status',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Transition project lifecycle status (active, on_hold, completed, archived, legal_hold)',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/projects/{projectId}/status')]
#[ExposeWire(path: '/internal/v1/projects/projects/transition-status', allowedCallers: ['crm', 'ai'], mutation: true)]
#[RequiresPermission('projects.project.edit', resourceParam: 'projectId', entityType: 'projects.project')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class TransitionProjectStatusAction
{
    public function __construct(
        private ProjectRepository $projects,
    ) {}

    #[\NoDiscard]
    public function execute(TransitionProjectStatusInput $in, OperationContext $ctx): TransitionProjectStatusOutput
    {
        $projectId = strtolower(trim($in->projectId));
        $targetStatus = strtolower(trim($in->targetStatus));
        if (! in_array($targetStatus, Project::ALLOWED_STATUSES, true)) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_status',
                sprintf('Unsupported target project status "%s".', $in->targetStatus),
            );
        }

        $existing = $this->projects->findById($projectId);
        if ($existing === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'projects.project_not_found', 'Project not found.');
        }

        $existing->assertMutable();

        $updated = new Project(
            id: $existing->id,
            companyId: $existing->companyId,
            code: $existing->code,
            title: $existing->title,
            kind: $existing->kind,
            visibility: $existing->visibility,
            status: $targetStatus,
            driveId: $existing->driveId,
            chatSpaceId: $existing->chatSpaceId,
            feedGroupId: $existing->feedGroupId,
            provisioningState: $existing->provisioningState,
            aclEpoch: $existing->aclEpoch,
            version: $in->expectedVersion + 1,
            ownerUserId: $existing->ownerUserId,
            features: $existing->features,
            scrumConfig: $existing->scrumConfig,
            customFields: $existing->customFields,
            createdAt: $existing->createdAt,
        );

        $eventType = $targetStatus === 'archived' ? 'core.entity.archived.v1' : 'core.entity.updated.v1';
        $idempotencyKey = $ctx->idempotencyKey ?? ('transition-project:'.$ctx->operationId->value);
        $saved = $this->projects->updateWithOutbox(
            updated: $updated,
            expectedVersion: $in->expectedVersion,
            accountId: $ctx->accountId->value,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyKey,
            eventType: $eventType,
            outboxPayload: [
                'project_id' => $updated->id,
                'changed_field_keys' => ['status'],
                'status_from' => $existing->status,
                'status_to' => $updated->status,
                'is_closed' => in_array($updated->status, ['completed', 'archived'], true),
                'acl_version' => $updated->aclEpoch,
            ],
            traceparent: $ctx->traceparent,
        );

        return new TransitionProjectStatusOutput(
            projectId: $saved->id,
            previousStatus: $existing->status,
            status: $saved->status,
            version: $saved->version,
        );
    }
}
