<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{EnsureProjectFeedGroupInput, EnsureProjectFeedGroupOutput};
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Modules\Feed\Contracts\FeedGroupStoragePort;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'feed.groups.ensure_project_group',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Ensure a deterministic UUIDv5 project feed group exists for a CRM project.',
)]
#[ExposeWire(path: '/internal/v1/feed/groups/ensure-project-group', allowedCallers: ['crm'])]
#[RequiresPermission('wire.feed.ensure_group')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class EnsureProjectFeedGroupAction
{
    private const string NAMESPACE_UUID = '018f1500-0000-7000-8000-00000000feed';

    public function __construct(private ?FeedGroupStoragePort $groups = null) {}

    #[\NoDiscard]
    public function execute(EnsureProjectFeedGroupInput $input, OperationContext $ctx): EnsureProjectFeedGroupOutput
    {
        if (!Uuid::isValid($input->projectId) || trim($input->name) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_project_group', 'Invalid project feed group parameters.');
        }
        if ($this->groups === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.groups_unavailable', 'Feed group storage port is unavailable.');
        }

        $access = FeedOperationScope::access($ctx, ['soc.group.create']);
        $groupId = Uuid::uuid5(self::NAMESPACE_UUID, $ctx->accountId->value.':'.$input->projectId)->toString();
        $existing = array_filter(
            $this->groups->list($access, null, 100),
            static fn (array $row): bool => $row['group_id'] === $groupId,
        );
        $created = $existing === [];
        if ($created) {
            $this->groups->create($access, $groupId, trim($input->name), null);
            foreach ($input->initialMemberIds as $memberId) {
                if (Uuid::isValid($memberId)) {
                    $this->groups->manageMember($access, $groupId, $memberId, 'add');
                }
            }
        }

        return new EnsureProjectFeedGroupOutput($groupId, $input->projectId, $created);
    }
}
