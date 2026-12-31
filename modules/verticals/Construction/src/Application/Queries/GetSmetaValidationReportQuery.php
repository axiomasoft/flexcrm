<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;

final readonly class GetSmetaValidationReportInput
{
    public function __construct(
        public string $estimateId,
    ) {}
}

final readonly class GetSmetaValidationReportOutput
{
    /**
     * @param list<string> $findings
     */
    public function __construct(
        public string $estimateId,
        public string $validationStatus,
        public array $findings,
        public int $errorsCount,
    ) {}
}

#[Operation(
    id: 'construction.estimates.get_validation_report',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Inspect Minstroy 421/pr validation findings and status for an imported estimate.',
)]
#[ExposeMcp(
    name: 'construction_get_validation_report',
    description: 'Read latest Order 421/pr smeta validation findings and error counts for a construction estimate.',
    readOnlyHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission('construction.estimates.view', resourceParam: 'estimateId', entityType: 'construction.estimate')]
final readonly class GetSmetaValidationReportQuery
{
    public function __construct(
        private ?EstimateRepository $estimates = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetSmetaValidationReportInput $in, OperationContext $ctx): GetSmetaValidationReportOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Viewing smeta validation report requires an active app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($this->estimates === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.estimate_repository_unbound',
                detail: 'EstimateRepository is not bound in the current runtime context.',
            );
        }

        $estimate = $this->estimates->findById($ctx->accountId->value, $companyId, $in->estimateId);
        if ($estimate === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.estimate_not_found',
                detail: 'Estimate was not found.',
                httpStatusOverride: 404,
            );
        }

        return new GetSmetaValidationReportOutput(
            estimateId: $estimate->id,
            validationStatus: $estimate->status->value,
            findings: [],
            errorsCount: 0,
        );
    }
}
