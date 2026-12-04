<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Actions;

use FlexCrm\Modules\Billing\Application\Services\BillingOrchestrationService;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class HandlePastDueRollbackInput
{
    public function __construct(
        public string $invoiceId,
        public string $addonSlotKey,
        public string $addonRevisionId,
    ) {}
}

final readonly class HandlePastDueRollbackOutput
{
    public function __construct(
        public string $invoiceId,
        public string $invoiceStatus,
        public string $addonSlotKey,
        public bool $rolledBack,
    ) {}
}

#[Operation(
    id: 'billing.dunning.handle_past_due_rollback',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Internal Billium orchestrator action marking a mid-cycle addon invoice overdue and rolling back only that addon revision.',
)]
#[RequiresPermission('billing.settlement.manage')]
final readonly class HandlePastDueRollbackAction
{
    public function __construct(
        private BillingOrchestrationService $orchestration,
    ) {}

    #[\NoDiscard]
    public function execute(HandlePastDueRollbackInput $in, OperationContext $ctx): HandlePastDueRollbackOutput
    {
        $result = $this->orchestration->handleOverdueMidCycleAddonInvoice(
            accountId: $ctx->accountId->value,
            invoiceId: $in->invoiceId,
            addonSlotKey: $in->addonSlotKey,
            addonRevisionId: $in->addonRevisionId,
        );

        return new HandlePastDueRollbackOutput(
            invoiceId: (string) ($result['invoice']['id'] ?? $in->invoiceId),
            invoiceStatus: (string) ($result['invoice']['status'] ?? 'overdue'),
            addonSlotKey: $in->addonSlotKey,
            rolledBack: $result['rolled_back'],
        );
    }
}
