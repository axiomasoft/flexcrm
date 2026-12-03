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
use JsonException;

#[Operation(
    id: 'projects.projects.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Update project metadata, visibility, features, and custom fields under OCC',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/projects/{projectId}')]
#[ExposeWire(path: '/internal/v1/projects/projects/update', allowedCallers: ['crm', 'ai'], mutation: true)]
#[RequiresPermission('projects.project.edit', resourceParam: 'projectId', entityType: 'projects.project')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class UpdateProjectAction
{
    public function __construct(
        private ProjectRepository $projects,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateProjectInput $in, OperationContext $ctx): UpdateProjectOutput
    {
        $existing = $this->projects->findById(strtolower(trim($in->projectId)));
        if ($existing === null) {
            throw new DomainProblem(
                ProblemCategory::NotFound,
                'projects.project_not_found',
                'Project not found.',
            );
        }

        $existing->assertMutable();

        $changedFields = [];
        if ($in->title !== null && trim($in->title) !== $existing->title) {
            $changedFields[] = 'title';
        }
        if ($in->visibility !== null && $in->visibility !== $existing->visibility) {
            $changedFields[] = 'visibility';
        }

        $features = $existing->features;
        if ($in->enabledFeatures !== null) {
            $changedFields[] = 'features';
            $features = [];
            foreach ($in->enabledFeatures as $featureKey) {
                $trimmed = trim($featureKey);
                if ($trimmed !== '') {
                    $features[$trimmed] = true;
                }
            }
        }

        $scrumConfig = $existing->scrumConfig;
        if ($in->scrumConfigJson !== null) {
            $changedFields[] = 'scrum_config';
            $scrumConfig = $this->decodeJsonObject($in->scrumConfigJson, 'scrumConfigJson');
        }

        $customFields = $existing->customFields;
        if ($in->customFieldsJson !== null) {
            $changedFields[] = 'custom_fields';
            $customFields = $this->decodeJsonObject($in->customFieldsJson, 'customFieldsJson');
        }

        $updated = new Project(
            id: $existing->id,
            companyId: $existing->companyId,
            code: $existing->code,
            title: $in->title !== null ? trim($in->title) : $existing->title,
            kind: $existing->kind,
            visibility: $in->visibility ?? $existing->visibility,
            status: $existing->status,
            driveId: $existing->driveId,
            chatSpaceId: $existing->chatSpaceId,
            feedGroupId: $existing->feedGroupId,
            provisioningState: $existing->provisioningState,
            aclEpoch: $existing->aclEpoch,
            version: $in->expectedVersion + 1,
            ownerUserId: $existing->ownerUserId,
            features: $features,
            scrumConfig: $scrumConfig,
            customFields: $customFields,
            createdAt: $existing->createdAt,
        );

        $idempotencyKey = $ctx->idempotencyKey ?? ('update-project:'.$ctx->operationId->value);
        $saved = $this->projects->updateWithOutbox(
            updated: $updated,
            expectedVersion: $in->expectedVersion,
            accountId: $ctx->accountId->value,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyKey,
            eventType: 'core.entity.updated.v1',
            outboxPayload: [
                'project_id' => $updated->id,
                'changed_field_keys' => $changedFields,
                'status_from' => $existing->status,
                'status_to' => $updated->status,
                'is_closed' => in_array($updated->status, ['completed', 'archived'], true),
                'acl_version' => $updated->aclEpoch,
            ],
            traceparent: $ctx->traceparent,
        );

        return new UpdateProjectOutput(
            projectId: $saved->id,
            title: $saved->title,
            visibility: $saved->visibility,
            status: $saved->status,
            aclEpoch: $saved->aclEpoch,
            version: $saved->version,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $rawJson, string $field): array
    {
        try {
            $decoded = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_json_object',
                sprintf('Field "%s" must contain a valid JSON object.', $field),
            );
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_json_object',
                sprintf('Field "%s" must decode to a JSON object.', $field),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
