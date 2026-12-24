<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Presentation\Projection;

use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectDepartmentBinding;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectEntityLink;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use FlexCrm\Modules\Projects\Domain\Services\ProjectAccessEvaluator;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Projects a unified `ProjectSpace` card for UI/API consumers with guest-safe entity link filtering
 * and Principal-Group URN metadata.
 */
final readonly class ProjectSpaceCardProjector
{
    public function __construct(
        private ProjectAccessEvaluator $accessEvaluator = new ProjectAccessEvaluator(),
    ) {}

    /**
     * @param list<ProjectDepartmentBinding> $departmentBindings
     * @param list<ProjectEntityLink> $entityLinks
     * @param list<string> $assignedOrFollowedEntityKeys
     * @return ?array{
     *     project_id: string,
     *     code: string,
     *     title: string,
     *     kind: string,
     *     visibility: string,
     *     status: string,
     *     is_legal_hold: bool,
     *     spaces: array{drive_id: string, chat_space_id: string, feed_group_id: string, provisioning_state: string},
     *     acl_epoch: int,
     *     effective_role: string,
     *     principal_group_urns: array{owner: string, moderator: string, member: string, guest: string},
     *     department_urns: list<string>,
     *     entity_links: list<array{entity_type: string, entity_id: string, expose_summary_to_guests: bool}>
     * }
     */
    #[\NoDiscard]
    public function projectCard(
        Project $project,
        OperationContext $ctx,
        ?ProjectMember $directMember,
        array $departmentBindings = [],
        array $entityLinks = [],
        array $assignedOrFollowedEntityKeys = [],
    ): ?array {
        $decision = $this->accessEvaluator->evaluateProjectAccess($project, $ctx, $directMember, $departmentBindings);
        if (! $decision['allowed'] || $decision['effectiveRole'] === null) {
            return null;
        }

        $visibleLinks = $this->accessEvaluator->filterVisibleEntityLinks(
            project: $project,
            links: $entityLinks,
            member: $directMember,
            effectiveRole: $decision['effectiveRole'],
            assignedOrFollowedEntityKeys: $assignedOrFollowedEntityKeys,
        );

        $deptUrns = [];
        foreach ($departmentBindings as $binding) {
            $deptUrns[] = $binding->departmentUrn()->value;
        }
        $deptUrns = array_values(array_unique($deptUrns));
        sort($deptUrns, SORT_STRING);

        $projectedLinks = [];
        foreach ($visibleLinks as $link) {
            $projectedLinks[] = [
                'entity_type' => $link->entityType,
                'entity_id' => $link->entityId,
                'expose_summary_to_guests' => $link->exposeSummaryToGuests,
            ];
        }

        return [
            'project_id' => $project->id,
            'code' => $project->code,
            'title' => $project->title,
            'kind' => $project->kind,
            'visibility' => $project->visibility,
            'status' => $project->status,
            'is_legal_hold' => $project->isLegalHold(),
            'spaces' => [
                'drive_id' => $project->driveId,
                'chat_space_id' => $project->chatSpaceId,
                'feed_group_id' => $project->feedGroupId,
                'provisioning_state' => $project->provisioningState,
            ],
            'acl_epoch' => $project->aclEpoch,
            'effective_role' => $decision['effectiveRole'],
            'principal_group_urns' => $project->principalGroupUrns(),
            'department_urns' => $deptUrns,
            'entity_links' => $projectedLinks,
        ];
    }
}
