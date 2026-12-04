<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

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

final readonly class TransferMemberInput
{
    public function __construct(
        public string $userUuid,
        public string $fromDepartmentId,
        public string $toDepartmentId,
    ) {}
}

final readonly class TransferMemberOutput
{
    public function __construct(
        public string $userUuid,
        public string $fromDepartmentId,
        public string $toDepartmentId,
        public int $orgEpoch,
    ) {}
}

#[Operation(
    id: 'org.members.transfer',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    summary: 'Transfer an organization member between departments and bump org cache epoch.',
)]
#[ExposeMcp(
    name: 'org_transfer_member',
    description: 'Transfer an employee from one department to another within the active company (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresPermission('org.member.transfer')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class TransferMemberAction
{
    /**
     * @param ?Closure(string, string, string, string): int $memberTransferHandler
     */
    public function __construct(
        private ?Closure $memberTransferHandler = null,
    ) {}

    #[\NoDiscard]
    public function execute(TransferMemberInput $in, OperationContext $ctx): TransferMemberOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'org.active_company_required',
            detail: 'Transferring a member requires an active company context.',
        );

        if ($this->memberTransferHandler === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'org.member_transfer_unbound',
                detail: 'Member transfer handler is not bound in the current runtime context.',
            );
        }

        $epoch = ($this->memberTransferHandler)($companyId, $in->userUuid, $in->fromDepartmentId, $in->toDepartmentId);

        return new TransferMemberOutput(
            userUuid: $in->userUuid,
            fromDepartmentId: $in->fromDepartmentId,
            toDepartmentId: $in->toDepartmentId,
            orgEpoch: $epoch,
        );
    }
}
