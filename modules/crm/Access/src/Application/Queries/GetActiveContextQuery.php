<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Queries;

use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetActiveContextInput
{
    public function __construct(
        public bool $includeVisibleCompanies = true,
    ) {}
}

final readonly class GetActiveContextOutput
{
    /**
     * @param list<string> $licensedSlots
     * @param list<string> $visibleCompanies
     */
    public function __construct(
        public string $activeCompanyUuid,
        public string $companyMode,
        public string $currentRoleUuid,
        public ?string $orgTreePath,
        public array $visibleCompanies,
        public array $licensedSlots,
    ) {}
}

#[Operation(
    id: 'access.session.get_context',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Return verified active role, company visibility mode, org ltree scope, and licensed slots.',
)]
#[ExposeMcp(
    name: 'access_get_active_context',
    description: 'Read verified active role, company scope, org ltree path, and licensed tariff slots for this session.',
    readOnlyHint: true,
)]
#[RequiresPermission('access.context.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class GetActiveContextQuery
{
    public function __construct() {}

    #[\NoDiscard]
    public function execute(GetActiveContextInput $in, OperationContext $ctx): GetActiveContextOutput
    {
        return new GetActiveContextOutput(
            activeCompanyUuid: $ctx->activeCompanyId?->value ?? '',
            companyMode: $ctx->companyMode,
            currentRoleUuid: $ctx->activeRoleId?->value ?? '',
            orgTreePath: $ctx->orgScopeLtree,
            visibleCompanies: $in->includeVisibleCompanies ? $ctx->visibleCompanyIds : [],
            licensedSlots: $ctx->licensedAppSlots,
        );
    }
}
