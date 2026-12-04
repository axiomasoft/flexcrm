<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Queries;

use Closure;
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
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        AifinaGetInvoiceReconciliationInput $input,
        OperationContext $ctx,
    ): AifinaGetInvoiceReconciliationOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = max(0, $ctx->deadlineMonotonicNs - 2_000_000_000);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, $nowNs);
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
        if ($this->scopeResolver !== null) {
            return ($this->scopeResolver)($ctx);
        }

        $accountId = $ctx->accountId->value;
        $companyId = $ctx->activeCompanyId?->value ?? ($ctx->visibleCompanyIds[0] ?? $accountId);
        $actorId = $ctx->actorUserId->value;
        $roleId = $ctx->activeRoleId?->value ?? $actorId;
        $seats = $ctx->hasLicensedAppSlot('app:accounting') ? ['app:accounting'] : [];
        $hash = FlexMcpScopeContext::computeHostScopeHash(
            accountId: $accountId,
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            userAppSeats: $seats,
            tariffSnapshotId: 'snap_ctx',
            policyEpoch: $ctx->policyEpoch,
            roleEpoch: 1,
            appSeatEpoch: 1,
        );

        return new FlexMcpScopeContext(
            accountId: $accountId,
            tenantDbName: 'acc_'.substr(str_replace('-', '', $accountId), 0, 16),
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            accountTariffSlots: $ctx->licensedAppSlots,
            accountTariffFeatures: ['aifina.core.enabled'],
            userAppSeats: $seats,
            activeRoleCapabilities: ['aifina.reconciliation.view'],
            agentAllowlist: null,
            revocationEpoch: 1,
            policyEpoch: $ctx->policyEpoch,
            roleEpoch: 1,
            appSeatEpoch: 1,
            tariffSnapshotId: 'snap_ctx',
            hostScopeHash: $hash,
            authTransport: 'ed25519_assertion',
        );
    }
}
