<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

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

final readonly class ReconcileExternalSubmissionInput
{
    public function __construct(
        public string $submissionId,
    ) {}
}

final readonly class ReconcileExternalSubmissionOutput
{
    public function __construct(
        public string $submissionId,
        public string $status,
        public ?string $externalReceiptRef,
    ) {}
}

#[Operation(
    id: 'construction.external.reconcile_submission',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Reconcile an external contractor or regulatory submission status by operation ID (S05).',
)]
#[ExposeMcp(
    name: 'construction_reconcile_submission',
    description: 'Query current reconciliation state of a submitted external contractor or FNS 691 package.',
    readOnlyHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction_external', requiresUserSeat: true)]
#[RequiresPermission('construction.sites.view', resourceParam: 'submissionId', entityType: 'construction.submission')]
final readonly class ReconcileExternalSubmissionQuery
{
    /**
     * @param ?Closure(string, string, string): ?array{status: string, receipt_ref: ?string} $submissionReader
     */
    public function __construct(
        private ?Closure $submissionReader = null,
    ) {}

    #[\NoDiscard]
    public function execute(ReconcileExternalSubmissionInput $in, OperationContext $ctx): ReconcileExternalSubmissionOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction_external') && ! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Reconciling submissions requires an app:construction or app:construction_external seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($this->submissionReader === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.submission_reader_unbound',
                detail: 'External submission reader is not bound.',
            );
        }

        $row = ($this->submissionReader)($ctx->accountId->value, $companyId, $in->submissionId);
        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.submission_not_found',
                detail: 'External submission was not found.',
                httpStatusOverride: 404,
            );
        }

        return new ReconcileExternalSubmissionOutput(
            submissionId: $in->submissionId,
            status: $row['status'],
            externalReceiptRef: $row['receipt_ref'],
        );
    }
}
