<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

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

final readonly class ApplySmetaRepairInput
{
    public function __construct(
        public string $estimateId,
        public string $estimateItemId,
        public string $proposalDigest,
        public string $normativeCode,
    ) {}
}

final readonly class ApplySmetaRepairOutput
{
    public function __construct(
        public string $estimateId,
        public string $estimateItemId,
        public string $appliedNormativeCode,
        public int $estimateVersion,
    ) {}
}

#[Operation(
    id: 'construction.estimates.apply_repair',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Apply a digest-pinned Order 421/pr repair proposal to an estimate line item.',
)]
#[ExposeMcp(
    name: 'construction_apply_smeta_repair',
    description: 'Commit a prepared Order 421/pr estimate line repair matching proposal digest (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission('construction.estimates.approve', resourceParam: 'estimateId', entityType: 'construction.estimate')]
final readonly class ApplySmetaRepairAction
{
    /**
     * @param ?Closure(string, string, string, string, string, string): int $repairApplier
     */
    public function __construct(
        private ?Closure $repairApplier = null,
    ) {}

    #[\NoDiscard]
    public function execute(ApplySmetaRepairInput $in, OperationContext $ctx): ApplySmetaRepairOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Applying smeta repairs requires an active app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($this->repairApplier === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.repair_applier_unbound',
                detail: 'Smeta repair applier is not bound.',
            );
        }

        $version = ($this->repairApplier)(
            $ctx->accountId->value,
            $companyId,
            $in->estimateId,
            $in->estimateItemId,
            $in->proposalDigest,
            $in->normativeCode,
        );

        return new ApplySmetaRepairOutput(
            estimateId: $in->estimateId,
            estimateItemId: $in->estimateItemId,
            appliedNormativeCode: $in->normativeCode,
            estimateVersion: $version,
        );
    }
}
