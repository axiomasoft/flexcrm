<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{FeedGroupItemDto, ListFeedGroupsInput, ListFeedGroupsOutput};
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Modules\Feed\Contracts\FeedGroupStoragePort;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.groups.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List feed groups in the active company scope.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/feed/groups')]
#[ExposeWire(path: '/internal/v1/feed/groups/list', allowedCallers: ['feed', 'crm', 'ai'], mutation: false)]
#[ExposeMcp(name: 'feed_groups_list', description: 'List feed groups accessible to the caller.', readOnlyHint: true)]
#[RequiresPermission('feed.group.view')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class ListFeedGroupsQuery
{
    public function __construct(private ?FeedGroupStoragePort $groups = null) {}

    #[\NoDiscard]
    public function execute(ListFeedGroupsInput $input, OperationContext $ctx): ListFeedGroupsOutput
    {
        if ($input->limit < 1 || $input->limit > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_limit', 'Feed group limit must be between 1 and 100.');
        }
        if ($this->groups === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.groups_unavailable', 'Feed group storage port is unavailable.');
        }

        $rows = $this->groups->list(FeedOperationScope::access($ctx), $input->cursor, $input->limit + 1);
        $hasNext = count($rows) > $input->limit;
        $rows = array_slice($rows, 0, $input->limit);
        $items = array_map(
            static fn (array $row): FeedGroupItemDto => new FeedGroupItemDto(
                (string) ($row['group_id'] ?? ''),
                (string) ($row['name'] ?? ''),
                (int) ($row['member_count'] ?? 0),
                false,
            ),
            $rows,
        );
        $nextCursor = $hasNext && $items !== [] ? $items[count($items) - 1]->groupId : null;

        return new ListFeedGroupsOutput(array_values($items), $nextCursor);
    }
}
