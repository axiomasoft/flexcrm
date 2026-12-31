<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use Closure;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

final readonly class GetEntityDiscussionInput
{
    public function __construct(
        public string $entityTypeKey,
        public string $entityId,
    ) {}
}

final readonly class GetEntityDiscussionOutput
{
    public function __construct(
        public string $entityTypeKey,
        public string $entityId,
        public ?string $discussionChannelId,
        public int $unreadCount,
    ) {}
}

#[Operation(
    id: 'entities.records.get_discussion',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    summary: 'Resolve bound messenger discussion channel metadata for an entity.',
)]
#[ExposeMcp(
    name: 'entities_get_discussion',
    description: 'Get bound discussion channel identifier and unread counter for a CRM entity.',
    readOnlyHint: true,
)]
#[RequiresPermission('entities.record.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class GetEntityDiscussionQuery
{
    /**
     * @param ?Closure(OperationContext, string, string): ?array{channel_id: string, unread_count: int} $discussionResolver
     */
    public function __construct(
        private ?Closure $discussionResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetEntityDiscussionInput $in, OperationContext $ctx): GetEntityDiscussionOutput
    {
        if ($this->discussionResolver === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'entities.discussion_resolver_unbound',
                detail: 'Entity discussion resolver is not bound in the current runtime context.',
            );
        }

        $res = ($this->discussionResolver)($ctx, $in->entityTypeKey, $in->entityId);

        return new GetEntityDiscussionOutput(
            entityTypeKey: $in->entityTypeKey,
            entityId: $in->entityId,
            discussionChannelId: $res !== null ? $res['channel_id'] : null,
            unreadCount: $res !== null ? $res['unread_count'] : 0,
        );
    }
}
