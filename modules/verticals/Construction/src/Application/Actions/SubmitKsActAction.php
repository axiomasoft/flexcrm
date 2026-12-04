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

final readonly class SubmitKsActInput
{
    public function __construct(
        public string $ks2ActId,
        public bool $sealStatutoryHold = true,
    ) {}
}

final readonly class SubmitKsActOutput
{
    public function __construct(
        public string $ks2ActId,
        public string $status,
        public ?string $statutoryHoldUntilIso,
    ) {}
}

#[Operation(
    id: 'construction.ks2.submit_act',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Sign and finalize a KS-2 acceptance act for statutory 402-FZ retention.',
)]
#[ExposeMcp(
    name: 'construction_submit_ks_act',
    description: 'Submit and finalize a KS-2 acceptance act with statutory 402-FZ retention (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission('construction.ks2.finalize', resourceParam: 'ks2ActId', entityType: 'construction.ks2_act')]
final readonly class SubmitKsActAction
{
    /**
     * @param ?Closure(string, string, string, bool): array{status: string, hold_until: ?string} $actSubmitter
     */
    public function __construct(
        private ?Closure $actSubmitter = null,
    ) {}

    #[\NoDiscard]
    public function execute(SubmitKsActInput $in, OperationContext $ctx): SubmitKsActOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Submitting KS-2 acts requires an active app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($this->actSubmitter === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.ks_act_submitter_unbound',
                detail: 'KS-2 act submitter is not bound.',
            );
        }

        $res = ($this->actSubmitter)($ctx->accountId->value, $companyId, $in->ks2ActId, $in->sealStatutoryHold);

        return new SubmitKsActOutput(
            ks2ActId: $in->ks2ActId,
            status: $res['status'],
            statutoryHoldUntilIso: $res['hold_until'],
        );
    }
}
