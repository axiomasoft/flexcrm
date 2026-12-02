<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{ManageFeedGroupMemberInput, ManageFeedGroupMemberOutput};
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Modules\Feed\Contracts\FeedGroupStoragePort;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'feed.groups.manage_member',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Add or remove a member from a feed group.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/feed/groups/{groupId}/members')]
#[ExposeWire(path: '/internal/v1/feed/groups/manage-member', allowedCallers: ['feed', 'ai'])]
#[ExposeMcp(name: 'feed_group_manage_member', description: 'Add or remove a user membership in a feed group.')]
#[RequiresPermission('feed.group.manage')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class ManageFeedGroupMemberAction
{
    public function __construct(private ?FeedGroupStoragePort $groups = null) {}

    #[\NoDiscard]
    public function execute(ManageFeedGroupMemberInput $input, OperationContext $ctx): ManageFeedGroupMemberOutput
    {
        if (!Uuid::isValid($input->groupId) || !Uuid::isValid($input->memberUserId)
            || !in_array($input->action, ['add', 'remove'], true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_group_member_request', 'Invalid group member operation payload.');
        }
        if ($this->groups === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.groups_unavailable', 'Feed group storage port is unavailable.');
        }

        $access = FeedOperationScope::access($ctx, ['soc.group.manage']);
        $state = $this->groups->manageMember($access, $input->groupId, $input->memberUserId, $input->action);

        return new ManageFeedGroupMemberOutput(
            $input->groupId,
            $input->memberUserId,
            $state,
        );
    }
}
