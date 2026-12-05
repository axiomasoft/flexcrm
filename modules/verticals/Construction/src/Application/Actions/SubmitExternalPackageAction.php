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

final readonly class SubmitExternalPackageInput
{
    public function __construct(
        public string $ks2ActId,
        public string $recipientParticipantId,
    ) {}
}

final readonly class SubmitExternalPackageOutput
{
    public function __construct(
        public string $submissionId,
        public string $ks2ActId,
        public string $dispatchStatus,
    ) {}
}

#[Operation(
    id: 'construction.external.submit_package',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Persist outbox intent and dispatch FNS 691@ external submission package via Proxyma (S05).',
)]
#[ExposeMcp(
    name: 'construction_submit_external_package',
    description: 'Dispatch FNS 691@ XML package to an external EDO participant (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction_external', requiresUserSeat: true)]
#[RequiresPermission('construction.ks2.dispatch_edo', resourceParam: 'ks2ActId', entityType: 'construction.ks2_act')]
final readonly class SubmitExternalPackageAction
{
    /**
     * @param ?Closure(string, string, string, string, OperationContext): array{submission_id: string, status: string} $packageDispatcher
     */
    public function __construct(
        private ?Closure $packageDispatcher = null,
    ) {}

    #[\NoDiscard]
    public function execute(SubmitExternalPackageInput $in, OperationContext $ctx): SubmitExternalPackageOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction_external') && ! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Submitting external packages requires an app:construction or app:construction_external seat.',
                httpStatusOverride: 403,
            );
        }

        if ($ctx->companyMode !== 'scoped') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'construction.scoped_company_required',
                detail: 'Submitting external packages requires a single scoped company context.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($this->packageDispatcher === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.package_dispatcher_unbound',
                detail: 'External EDO package dispatcher is not bound.',
            );
        }

        $res = ($this->packageDispatcher)($ctx->accountId->value, $companyId, $in->ks2ActId, $in->recipientParticipantId, $ctx);

        return new SubmitExternalPackageOutput(
            submissionId: $res['submission_id'],
            ks2ActId: $in->ks2ActId,
            dispatchStatus: $res['status'],
        );
    }
}
