<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectAssignedEntityReader;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectDepartmentBindingRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectEntityLinkRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectMemberRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Services\ProjectAccessEvaluator;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'projects.projects.get',
    mutation: false,
    summary: 'Get project workspace details, Principal-Group URNs, and guest-filtered entity links',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/projects/{projectId}')]
#[ExposeWire(path: '/internal/v1/projects/projects/get', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'projects_get',
    description: 'Get project workspace card including deterministic Drive/Chat/Feed UUIDv5s, Principal-Group URNs, and guest-filtered entity links.',
    readOnlyHint: true,
)]
#[RequiresPermission('projects.project.view', resourceParam: 'projectId', entityType: 'projects.project')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class GetProjectQuery
{
    public function __construct(
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private ProjectDepartmentBindingRepository $departmentBindings,
        private ProjectEntityLinkRepository $entityLinks,
        private ProjectAccessEvaluator $accessEvaluator = new ProjectAccessEvaluator(),
        private ?ProjectAssignedEntityReader $assignedEntityReader = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetProjectInput $in, OperationContext $ctx): GetProjectOutput
    {
        $projectId = strtolower(trim($in->projectId));
        $project = $this->projects->findById($projectId);
        if ($project === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'projects.project_not_found', 'Project not found.');
        }

        $directMember = $this->members->findMember($project->id, $ctx->actorUserId->value);
        $deptBindings = $this->departmentBindings->listByProject($project->id);
        $decision = $this->accessEvaluator->evaluateProjectAccess($project, $ctx, $directMember, $deptBindings);

        if (! $decision['allowed'] || $decision['effectiveRole'] === null) {
            // Anti-oracle: indistinguishable not_found / denied on external read
            throw new DomainProblem(ProblemCategory::NotFound, 'projects.project_not_found', 'Project not found.');
        }

        $allLinks = $this->entityLinks->listByProject($project->id);
        $assignedOrFollowedEntityKeys = $this->assignedEntityReader !== null
            ? $this->assignedEntityReader->listAssignedOrFollowedEntityKeys($project, $ctx, $allLinks)
            : [];
        $visibleLinks = $this->accessEvaluator->filterVisibleEntityLinks(
            project: $project,
            links: $allLinks,
            member: $directMember,
            effectiveRole: $decision['effectiveRole'],
            assignedOrFollowedEntityKeys: $assignedOrFollowedEntityKeys,
        );

        $serializedLinks = [];
        foreach ($visibleLinks as $link) {
            $serializedLinks[] = [
                'entity_type' => $link->entityType,
                'entity_id' => $link->entityId,
                'expose_summary_to_guests' => $link->exposeSummaryToGuests,
            ];
        }

        /** @var array<string, bool> $boolFeatures */
        $boolFeatures = [];
        foreach ($project->features as $key => $val) {
            $boolFeatures[(string) $key] = (bool) $val;
        }

        return new GetProjectOutput(
            projectId: $project->id,
            code: $project->code,
            title: $project->title,
            kind: $project->kind,
            visibility: $project->visibility,
            status: $project->status,
            driveId: $project->driveId,
            chatSpaceId: $project->chatSpaceId,
            feedGroupId: $project->feedGroupId,
            provisioningState: $project->provisioningState,
            aclEpoch: $project->aclEpoch,
            version: $project->version,
            ownerUserId: $project->ownerUserId,
            effectiveProjectRole: $decision['effectiveRole'],
            principalGroupUrns: $project->principalGroupUrns(),
            actorPrincipalUrns: $decision['principalUrns'],
            visibleEntityLinks: $serializedLinks,
            features: $boolFeatures,
        );
    }
}
