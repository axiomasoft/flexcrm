<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Queries;

use FlexCrm\Modules\Boards\Domain\Contracts\BoardRepository;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(
    id: 'boards.boards.list',
    mutation: false,
    summary: 'List visible Kanban, Scrum, Gantt, and personal_plan boards',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/boards')]
#[ExposeWire(path: '/internal/v1/boards/boards/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'boards_list',
    description: 'List visible boards (stage_backed, board_custom, personal_plan) filtered by project or entity type.',
    readOnlyHint: true,
)]
#[RequiresPermission('boards.board.view')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'boards.core.enabled')]
final readonly class ListBoardsQuery
{
    public function __construct(
        private BoardRepository $boards,
    ) {}

    #[\NoDiscard]
    public function execute(ListBoardsInput $in, OperationContext $ctx): ListBoardsOutput
    {
        $clampedLimit = max(1, min(50, $in->limit));
        $rows = $this->boards->listVisible(
            projectId: $in->projectId !== null ? strtolower(trim($in->projectId)) : null,
            entityType: $in->entityType !== null ? strtolower(trim($in->entityType)) : null,
            columnMode: $in->columnMode !== null ? strtolower(trim($in->columnMode)) : null,
            limit: $clampedLimit,
        );

        $items = [];
        foreach ($rows as $board) {
            if (! in_array($board->companyId, $ctx->visibleScopeIds, true)) {
                continue;
            }
            if ($board->isPersonalPlan() && $board->ownerUserId !== $ctx->actorId->value) {
                continue;
            }
            $items[] = [
                'board_id' => $board->id,
                'title' => $board->title,
                'column_mode' => $board->columnMode,
                'entity_type' => $board->entityType,
                'project_id' => $board->projectId,
                'owner_user_id' => $board->ownerUserId,
                'sprint_id' => $board->sprintId,
                'sub_group_by_field' => $board->subGroupByField,
                'version' => $board->version,
                'allowed_operations' => [
                    'boards.cards.get',
                    'boards.cards.move',
                ],
            ];
        }

        return new ListBoardsOutput($items);
    }
}
