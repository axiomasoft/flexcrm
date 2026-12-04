<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class RevokeEntityShareInput
{
    public function __construct(
        public string $shareId,
    ) {}
}

final readonly class RevokeEntityShareOutput
{
    public function __construct(
        public string $shareId,
        public bool $revoked,
    ) {}
}

#[Operation(
    id: 'access.shares.revoke',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    summary: 'Revoke an existing entity share grant after HITL confirmation.',
)]
#[ExposeMcp(
    name: 'access_revoke_entity_share',
    description: 'Revoke an existing entity share permission grant (requires confirmation).',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('access.share.revoke')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class RevokeEntityShareAction
{
    /**
     * @param ?Closure(string, string, string): bool $shareRevoker
     */
    public function __construct(
        private ?Closure $shareRevoker = null,
    ) {}

    #[\NoDiscard]
    public function execute(RevokeEntityShareInput $in, OperationContext $ctx): RevokeEntityShareOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'access.active_company_required',
            detail: 'Revoking an entity share requires an active company context.',
        );

        if ($this->shareRevoker === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'access.share_revoker_unbound',
                detail: 'Entity share revoker port is not bound in the current runtime context.',
            );
        }

        $revoked = ($this->shareRevoker)($ctx->accountId->value, $companyId, $in->shareId);

        return new RevokeEntityShareOutput(
            shareId: $in->shareId,
            revoked: $revoked,
        );
    }
}
