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

final readonly class AifinaGetCounterpartyBalanceInput
{
    public function __construct(
        public string $counterpartyRef,
        public ?string $asOfDate = null,
    ) {}
}

final readonly class AifinaGetCounterpartyBalanceOutput
{
    public function __construct(
        public string $counterpartyRef,
        public int $receivable62Minor,
        public int $payable60Minor,
        public int $netBalanceMinor,
        public string $currencyCode,
    ) {}
}

#[Operation(
    id: 'aifina.ledger.get_counterparty_balance',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Read counterparty receivable (62) and payable (60) balances from iFina via Proxyma MCP seam',
)]
#[ExposeMcp(
    name: 'aifina_get_counterparty_balance',
    description: 'Read counterparty receivable (62) and payable (60) balances and open items from iFina.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'aifina.core.enabled', appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission('aifina.ledger.view')]
final readonly class AifinaGetCounterpartyBalanceQuery
{
    public const string TOOL_NAME = 'aifina_get_counterparty_balance';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        AifinaGetCounterpartyBalanceInput $input,
        OperationContext $ctx,
    ): AifinaGetCounterpartyBalanceOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = max(0, $ctx->deadlineMonotonicNs - 2_000_000_000);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, $nowNs);
    }

    #[\NoDiscard]
    public function executeWithScope(
        AifinaGetCounterpartyBalanceInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): AifinaGetCounterpartyBalanceOutput {
        $args = ['counterparty_ref' => $input->counterpartyRef];
        if ($input->asOfDate !== null) {
            $args['as_of_date'] = $input->asOfDate;
        }

        $result = $this->executor->execute(
            scope: $scope,
            toolName: self::TOOL_NAME,
            rawArguments: $args,
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $nowMonotonicNs,
        );

        /** @var array<string, mixed> $content */
        $content = is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : [];
        $rec = isset($content['receivable_62_minor']) ? (int) $content['receivable_62_minor'] : 0;
        $pay = isset($content['payable_60_minor']) ? (int) $content['payable_60_minor'] : 0;

        return new AifinaGetCounterpartyBalanceOutput(
            counterpartyRef: (string) ($content['counterparty_ref'] ?? $input->counterpartyRef),
            receivable62Minor: $rec,
            payable60Minor: $pay,
            netBalanceMinor: isset($content['net_balance_minor']) ? (int) $content['net_balance_minor'] : ($rec - $pay),
            currencyCode: (string) ($content['currency_code'] ?? 'RUB'),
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
            activeRoleCapabilities: ['aifina.ledger.view'],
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
