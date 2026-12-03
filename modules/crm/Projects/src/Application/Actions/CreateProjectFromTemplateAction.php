<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Services\ProjectProvisioningOrchestrator;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use FlexCrm\Modules\Projects\Domain\ValueObjects\DeterministicSpaceIds;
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
use JsonException;

#[Operation(
    id: 'projects.projects.create_from_template',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Create a project collaboration workspace from template with deterministic UUIDv5 Drive/Chat/Feed spaces',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/projects/from-template', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/projects/projects/create-from-template', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'projects_create_from_template',
    description: 'Create a project workspace from template with deterministic UUIDv5 Drive, Chat, and Feed spaces and O(1) Principal-Group URNs.',
)]
#[RequiresPermission('projects.project.create')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class CreateProjectFromTemplateAction
{
    public function __construct(
        private ProjectRepository $projects,
    ) {}

    #[\NoDiscard]
    public function execute(CreateProjectFromTemplateInput $in, OperationContext $ctx): CreateProjectFromTemplateOutput
    {
        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.active_company_required',
                'Creating a project requires an active company context.',
            );
        }

        $projectId = UuidV7::generate();
        $spaceIds = DeterministicSpaceIds::forProject($ctx->accountId->value, $projectId);
        $features = $this->resolveTemplateFeatures($in->kind, $in->templateKey, $in->enabledFeatures);
        $scrumConfig = $this->decodeJsonObject($in->scrumConfigJson, 'scrumConfigJson');
        $customFields = $this->decodeJsonObject($in->customFieldsJson, 'customFieldsJson');
        $seedFolders = $in->seedFolders !== [] ? $in->seedFolders : ProjectProvisioningOrchestrator::DEFAULT_DRIVE_SEED_FOLDERS;

        $project = new Project(
            id: $projectId,
            companyId: $ctx->activeCompanyId->value,
            code: trim($in->code),
            title: trim($in->title),
            kind: $in->kind,
            visibility: $in->visibility,
            status: 'active',
            driveId: $spaceIds->driveId,
            chatSpaceId: $spaceIds->chatSpaceId,
            feedGroupId: $spaceIds->feedGroupId,
            provisioningState: 'provisioning',
            aclEpoch: 1,
            version: 1,
            ownerUserId: $ctx->actorUserId->value,
            features: $features,
            scrumConfig: $scrumConfig,
            customFields: $customFields,
        );

        $ownerMember = new ProjectMember(
            id: UuidV7::generate(),
            projectId: $projectId,
            companyId: $ctx->activeCompanyId->value,
            userId: $ctx->actorUserId->value,
            projectRole: 'project_owner',
            guestScope: 'project_wide',
            requiredAppSeat: null,
        );

        $idempotencyKey = $ctx->idempotencyKey ?? ('create-project:'.$ctx->operationId->value);
        $principalUrns = $project->principalGroupUrns();

        $outboxPayload = [
            'intent' => 'ensure_project_spaces',
            'events' => ['core.entity.created.v1', 'projects.project.created.v1'],
            'project_id' => $project->id,
            'code' => $project->code,
            'title' => $project->title,
            'kind' => $project->kind,
            'visibility' => $project->visibility,
            'drive_id' => $project->driveId,
            'chat_space_id' => $project->chatSpaceId,
            'feed_group_id' => $project->feedGroupId,
            'acl_epoch' => $project->aclEpoch,
            'owner_user_id' => $project->ownerUserId,
            'member_user_ids' => [$project->ownerUserId],
            'seed_folders' => array_values(array_unique($seedFolders)),
            'principal_group_urns' => $principalUrns,
            'template_key' => $in->templateKey,
        ];

        $saved = $this->projects->createWithOutbox(
            project: $project,
            ownerMember: $ownerMember,
            accountId: $ctx->accountId->value,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyKey,
            outboxPayload: $outboxPayload,
            traceparent: $ctx->traceparent,
        );

        return new CreateProjectFromTemplateOutput(
            projectId: $saved->id,
            code: $saved->code,
            title: $saved->title,
            kind: $saved->kind,
            visibility: $saved->visibility,
            status: $saved->status,
            driveId: $saved->driveId,
            chatSpaceId: $saved->chatSpaceId,
            feedGroupId: $saved->feedGroupId,
            provisioningState: $saved->provisioningState,
            aclEpoch: $saved->aclEpoch,
            version: $saved->version,
            principalGroupUrns: $principalUrns,
        );
    }

    /**
     * @param list<string> $enabledFeatures
     * @return array<string, bool>
     */
    private function resolveTemplateFeatures(string $kind, ?string $templateKey, array $enabledFeatures): array
    {
        $defaults = [
            'tasks' => true,
            'boards' => true,
            'drive' => true,
            'chat' => true,
            'feed' => true,
            'scrum_sprints' => $kind === 'scrum' || $templateKey === 'scrum_team',
            'extranet_guest_zone' => $kind === 'extranet' || $templateKey === 'client_extranet',
        ];

        foreach ($enabledFeatures as $featureKey) {
            $trimmed = trim($featureKey);
            if ($trimmed !== '') {
                $defaults[$trimmed] = true;
            }
        }

        return $defaults;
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
