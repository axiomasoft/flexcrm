<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{EnsureProjectFeedGroupInput, EnsureProjectFeedGroupOutput};
use FlexCrm\Modules\Feed\Contracts\FeedGroupStorage;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.groups.ensure_project_group',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Ensure the private Feed group owned by a CRM project.',
)]
#[ExposeWire(path: '/internal/v1/feed/groups/ensure-project-group', allowedCallers: ['crm'])]
#[RequiresPermission('wire.feed.ensure_group')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class EnsureProjectFeedGroupAction
{
    public const string PATH = '/internal/v1/feed/groups/ensure-project-group';
    public const string OPERATION = 'feed.groups.ensure_project_group';

    public function __construct(
        private FeedGroupStorage $groups,
        private FeedAccess $owner,
        private ?string $limit,
    ) {}

    #[\NoDiscard]
    public function execute(EnsureProjectFeedGroupInput $input, OperationContext $ctx): EnsureProjectFeedGroupOutput
    {
        $this->owner->require('wire.feed.ensure_group');
        if ($ctx->channel !== 'wire' || $ctx->callerCell !== 'crm' || $ctx->idempotencyKey === null
            || $ctx->accountId->value !== $this->owner->accountId() || $ctx->activeCompanyId?->value !== $this->owner->companyId()
            || $ctx->actorUserId->value !== $this->owner->actorId() || $ctx->activeRoleId?->value !== $this->owner->scope->activeRoleId
            || $ctx->isExpired(hrtime(true))) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.project_owner_required', 'Verified CRM command required.');
        }

        return $this->groups->ensureProject($this->owner, $input, $this->limit);
    }
}
