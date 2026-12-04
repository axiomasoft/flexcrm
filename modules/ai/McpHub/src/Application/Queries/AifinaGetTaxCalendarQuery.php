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

final readonly class AifinaGetTaxCalendarInput
{
    public function __construct(
        public int $taxYear,
        public ?int $quarter = null,
    ) {}
}

final readonly class AifinaTaxDeadlineOutput
{
    public function __construct(
        public string $taxCode,
        public string $dueDate,
        public int $accruedAmountMinor,
        public string $filingStatus,
    ) {}
}

final readonly class AifinaGetTaxCalendarOutput
{
    /**
     * @param list<AifinaTaxDeadlineOutput> $deadlines
     */
    public function __construct(
        public int $taxYear,
        public array $deadlines,
    ) {}
}

#[Operation(
    id: 'aifina.tax.get_calendar',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Read upcoming statutory tax deadlines and accrued minor-unit obligations from iFina via Proxyma MCP seam',
)]
#[ExposeMcp(
    name: 'aifina_get_tax_calendar',
    description: 'Read upcoming statutory tax deadlines and accrued minor-unit obligations from iFina.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'aifina.core.enabled', appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission('aifina.tax.view')]
final readonly class AifinaGetTaxCalendarQuery
{
    public const string TOOL_NAME = 'aifina_get_tax_calendar';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        AifinaGetTaxCalendarInput $input,
        OperationContext $ctx,
    ): AifinaGetTaxCalendarOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = max(0, $ctx->deadlineMonotonicNs - 2_000_000_000);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, $nowNs);
    }

    #[\NoDiscard]
    public function executeWithScope(
        AifinaGetTaxCalendarInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): AifinaGetTaxCalendarOutput {
        $args = ['tax_year' => $input->taxYear];
        if ($input->quarter !== null) {
            $args['quarter'] = $input->quarter;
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
        $rawDeadlines = is_array($content['deadlines'] ?? null) ? $content['deadlines'] : [];
        $items = [];
        foreach ($rawDeadlines as $row) {
            if (! is_array($row)) {
                continue;
            }
            $items[] = new AifinaTaxDeadlineOutput(
                taxCode: (string) ($row['tax_code'] ?? ''),
                dueDate: (string) ($row['due_date'] ?? ''),
                accruedAmountMinor: isset($row['accrued_amount_minor']) ? (int) $row['accrued_amount_minor'] : 0,
                filingStatus: (string) ($row['filing_status'] ?? 'scheduled'),
            );
        }

        return new AifinaGetTaxCalendarOutput(
            taxYear: $input->taxYear,
            deadlines: $items,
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
            activeRoleCapabilities: ['aifina.tax.view'],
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
