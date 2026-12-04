<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Actions;

use FlexCrm\Modules\Billing\Application\Services\BillingOrchestrationService;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class IssueRefundWithFreezeInput
{
    public function __construct(
        public string $invoiceId,
        public string $grantId,
        public string $refundCommandId,
        public int $refundGrossMinor,
        public int $refundAiCreditsMinor = 0,
    ) {}
}

final readonly class IssueRefundWithFreezeOutput
{
    public function __construct(
        public string $invoiceId,
        public string $refundCommandId,
        public int $refundGrossMinor,
        public string $receiptStage,
        public string $edoDocument,
        public string $status,
    ) {}
}

#[Operation(
    id: 'billing.refunds.issue_with_freeze',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Internal Billium orchestrator action issuing a fiscal refund strictly after verifying grant freeze and AI credit balance.',
)]
#[RequiresPermission('billing.settlement.manage')]
final readonly class IssueRefundWithFreezeAction
{
    public function __construct(
        private BillingOrchestrationService $orchestration,
    ) {}

    #[\NoDiscard]
    public function execute(IssueRefundWithFreezeInput $in, OperationContext $ctx): IssueRefundWithFreezeOutput
    {
        $result = $this->orchestration->issueRefundWithFreeze(
            accountId: $ctx->accountId->value,
            invoiceId: $in->invoiceId,
            grantId: $in->grantId,
            refundCommandId: $in->refundCommandId,
            refundGrossMinor: $in->refundGrossMinor,
            refundAiCreditsMinor: $in->refundAiCreditsMinor,
        );

        return new IssueRefundWithFreezeOutput(
            invoiceId: (string) ($result['invoice_id'] ?? $in->invoiceId),
            refundCommandId: (string) ($result['refund_command_id'] ?? $in->refundCommandId),
            refundGrossMinor: (int) ($result['refund_gross_minor'] ?? $in->refundGrossMinor),
            receiptStage: (string) ($result['receipt_stage'] ?? 'refund'),
            edoDocument: (string) ($result['edo_document'] ?? 'ukd_502'),
            status: (string) ($result['status'] ?? 'issued'),
        );
    }
}
