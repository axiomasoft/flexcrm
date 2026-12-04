<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class AifinaGetInvoiceReconciliationInput
{
    public function __construct(
        public string $externalInvoiceRef,
    ) {}
}

final readonly class AifinaGetInvoiceReconciliationOutput
{
    public function __construct(
        public string $externalInvoiceRef,
        public string $reconciliationStatus,
        public int $invoicedAmountMinor,
        public int $settledAmountMinor,
        public int $discrepancyMinor,
    ) {}
}

#[Operation(
    id: 'aifina.reconciliation.get_invoice',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Inspect invoice reconciliation status and settlement discrepancies in iFina via Proxyma MCP seam',
)]
#[ExposeMcp(
    name: 'aifina_get_invoice_reconciliation',
    description: 'Inspect primary billing reconciliation status and settlement discrepancies in iFina.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'aifina.core.enabled', appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission('aifina.reconciliation.view')]
final readonly class AifinaGetInvoiceReconciliationQuery
{
    public const string TOOL_NAME = 'aifina_get_invoice_reconciliation';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     * @param ?Closure(): int $monotonicClock
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
        private ?Closure $monotonicClock = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        AifinaGetInvoiceReconciliationInput $input,
        OperationContext $ctx,
    ): AifinaGetInvoiceReconciliationOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = $this->monotonicClock !== null ? (int) ($this->monotonicClock)() : (int) hrtime(true);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, max(0, $nowNs));
    }

    #[\NoDiscard]
    public function executeWithScope(
        AifinaGetInvoiceReconciliationInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): AifinaGetInvoiceReconciliationOutput {
        $result = $this->executor->execute(
            scope: $scope,
            toolName: self::TOOL_NAME,
            rawArguments: ['external_invoice_ref' => $input->externalInvoiceRef],
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $nowMonotonicNs,
        );

        /** @var array<string, mixed> $content */
        $content = is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : [];
        $invoiced = isset($content['invoiced_amount_minor']) ? (int) $content['invoiced_amount_minor'] : 0;
        $settled = isset($content['settled_amount_minor']) ? (int) $content['settled_amount_minor'] : 0;

        return new AifinaGetInvoiceReconciliationOutput(
            externalInvoiceRef: (string) ($content['external_invoice_ref'] ?? $input->externalInvoiceRef),
            reconciliationStatus: (string) ($content['reconciliation_status'] ?? 'matched'),
            invoicedAmountMinor: $invoiced,
            settledAmountMinor: $settled,
            discrepancyMinor: isset($content['discrepancy_minor']) ? (int) $content['discrepancy_minor'] : ($invoiced - $settled),
        );
    }

    private function resolveScope(OperationContext $ctx): FlexMcpScopeContext
    {
        if ($this->scopeResolver === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.scope_context_required',
                detail: sprintf('%s::execute() requires an authoritative FlexMcpScopeContext resolver (fail-closed S08/S11).', self::class),
                httpStatusOverride: 401,
            );
        }

        $scope = ($this->scopeResolver)($ctx);
        if ($scope->accountId !== $ctx->accountId->value || $scope->actorId !== $ctx->actorUserId->value) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'mcp.scope_context_mismatch',
                detail: 'Resolved FlexMcpScopeContext does not match OperationContext boundary identity.',
                httpStatusOverride: 403,
            );
        }

        return $scope;
    }
}
