<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'projects.projects.list',
    mutation: false,
    summary: 'List visible project workspaces with deterministic space IDs and provisioning state',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/projects')]
#[ExposeWire(path: '/internal/v1/projects/projects/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'projects_list',
    description: 'List visible project workspaces with deterministic UUIDv5 Drive, Chat, and Feed IDs and current provisioning state.',
    readOnlyHint: true,
)]
#[RequiresPermission('projects.project.view')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class ListProjectsQuery
{
    public function __construct(
        private ProjectRepository $projects,
    ) {}

    #[\NoDiscard]
    public function execute(ListProjectsInput $in, OperationContext $ctx): ListProjectsOutput
    {
        $clampedLimit = max(1, min(50, $in->limit));
        $rows = $this->projects->listVisible(
            status: $in->status !== null ? strtolower(trim($in->status)) : null,
            kind: $in->kind !== null ? strtolower(trim($in->kind)) : null,
            limit: $clampedLimit,
            afterId: $in->afterId !== null ? strtolower(trim($in->afterId)) : null,
            companyIds: $ctx->visibleCompanyIds,
        );

        $items = [];
        foreach ($rows as $project) {
            if (! in_array($project->companyId, $ctx->visibleCompanyIds, true)) {
                continue;
            }
            $items[] = [
                'project_id' => $project->id,
                'code' => $project->code,
                'title' => $project->title,
                'kind' => $project->kind,
                'visibility' => $project->visibility,
                'status' => $project->status,
                'drive_id' => $project->driveId,
                'chat_space_id' => $project->chatSpaceId,
                'feed_group_id' => $project->feedGroupId,
                'provisioning_state' => $project->provisioningState,
                'acl_epoch' => $project->aclEpoch,
                'version' => $project->version,
                'owner_user_id' => $project->ownerUserId,
            ];
        }

        $nextAfterId = count($items) === $clampedLimit && $items !== []
            ? (string) $items[array_key_last($items)]['project_id']
            : null;

        return new ListProjectsOutput(
            items: $items,
            nextAfterId: $nextAfterId,
        );
    }
}
