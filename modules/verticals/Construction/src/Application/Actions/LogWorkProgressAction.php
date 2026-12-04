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

final readonly class LogWorkProgressInput
{
    public function __construct(
        public string $workOrderId,
        public string $completedQtyDecimal,
        public string $evidenceNote,
    ) {}
}

final readonly class LogWorkProgressOutput
{
    public function __construct(
        public string $progressEntryId,
        public string $workOrderId,
        public string $status,
    ) {}
}

#[Operation(
    id: 'construction.work_orders.log_progress',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Record KS-6a work order completion progress entry after HITL confirmation.',
)]
#[ExposeMcp(
    name: 'construction_log_work_progress',
    description: 'Log KS-6a executed quantity progress on a work order (requires confirmation).',
    idempotentHint: false,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission('construction.work_orders.report_progress', resourceParam: 'workOrderId', entityType: 'construction.work_order')]
final readonly class LogWorkProgressAction
{
    /**
     * @param ?Closure(string, string, string, string, string): string $progressLogger
     */
    public function __construct(
        private ?Closure $progressLogger = null,
    ) {}

    #[\NoDiscard]
    public function execute(LogWorkProgressInput $in, OperationContext $ctx): LogWorkProgressOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Logging work progress requires an active app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($this->progressLogger === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.progress_logger_unbound',
                detail: 'Work progress logger port is not bound.',
            );
        }

        $entryId = ($this->progressLogger)(
            $ctx->accountId->value,
            $companyId,
            $in->workOrderId,
            $in->completedQtyDecimal,
            $in->evidenceNote,
        );

        return new LogWorkProgressOutput(
            progressEntryId: $entryId,
            workOrderId: $in->workOrderId,
            status: 'submitted',
        );
    }
}
