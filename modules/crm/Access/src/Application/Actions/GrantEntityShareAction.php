<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use Closure;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

final readonly class GrantEntityShareInput
{
    public function __construct(
        public string $entityTypeKey,
        public string $entityId,
        public string $targetPrincipalId,
        public string $accessMode = 'read',
        public ?string $expiresAtIso = null,
    ) {}
}

final readonly class GrantEntityShareOutput
{
    public function __construct(
        public string $shareId,
        public string $entityTypeKey,
        public string $entityId,
        public string $accessMode,
    ) {}
}

#[Operation(
    id: 'access.shares.grant',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    summary: 'Grant bounded entity share ACL entry after HITL confirmation.',
)]
#[ExposeMcp(
    name: 'access_grant_entity_share',
    description: 'Grant bounded read/edit share permission on an entity to a user or role (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresPermission('access.share.grant')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class GrantEntityShareAction
{
    /**
     * @param ?Closure(string, string, string, string, string, string, ?string): string $shareGranter
     */
    public function __construct(
        private ?Closure $shareGranter = null,
    ) {}

    #[\NoDiscard]
    public function execute(GrantEntityShareInput $in, OperationContext $ctx): GrantEntityShareOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'access.active_company_required',
            detail: 'Granting an entity share requires an active company context.',
        );

        if ($this->shareGranter === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'access.share_granter_unbound',
                detail: 'Entity share granter port is not bound in the current runtime context.',
            );
        }

        $shareId = ($this->shareGranter)(
            $ctx->accountId->value,
            $companyId,
            $in->entityTypeKey,
            $in->entityId,
            $in->targetPrincipalId,
            $in->accessMode,
            $in->expiresAtIso,
        );

        return new GrantEntityShareOutput(
            shareId: $shareId,
            entityTypeKey: $in->entityTypeKey,
            entityId: $in->entityId,
            accessMode: $in->accessMode,
        );
    }
}
