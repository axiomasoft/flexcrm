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

final readonly class AifinaListBankStatementsInput
{
    public function __construct(
        public string $statementDateFrom,
        public string $statementDateTo,
        public ?string $bankAccountCode = null,
        public int $limit = 25,
    ) {}
}

final readonly class AifinaBankStatementLineOutput
{
    public function __construct(
        public string $statementLineId,
        public string $operationDate,
        public string $direction,
        public int $amountMinor,
        public string $matchStatus,
    ) {}
}

final readonly class AifinaListBankStatementsOutput
{
    /**
     * @param list<AifinaBankStatementLineOutput> $lines
     */
    public function __construct(
        public array $lines,
    ) {}
}

#[Operation(
    id: 'aifina.bank.list_statements',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List imported bank statement lines and settlement matches from iFina via Proxyma MCP seam',
)]
#[ExposeMcp(
    name: 'aifina_list_bank_statements',
    description: 'List imported bank statement lines and settlement matches from iFina.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'aifina.core.enabled', appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission('aifina.bank.view')]
final readonly class AifinaListBankStatementsQuery
{
    public const string TOOL_NAME = 'aifina_list_bank_statements';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        AifinaListBankStatementsInput $input,
        OperationContext $ctx,
    ): AifinaListBankStatementsOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = max(0, $ctx->deadlineMonotonicNs - 2_000_000_000);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, $nowNs);
    }

    #[\NoDiscard]
    public function executeWithScope(
        AifinaListBankStatementsInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): AifinaListBankStatementsOutput {
        $args = [
            'statement_date_from' => $input->statementDateFrom,
            'statement_date_to' => $input->statementDateTo,
            'limit' => $input->limit,
        ];
        if ($input->bankAccountCode !== null) {
            $args['bank_account_code'] = $input->bankAccountCode;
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
        $rawLines = is_array($content['lines'] ?? null) ? $content['lines'] : [];
        $lines = [];
        foreach ($rawLines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $lines[] = new AifinaBankStatementLineOutput(
                statementLineId: (string) ($line['statement_line_id'] ?? ''),
                operationDate: (string) ($line['operation_date'] ?? ''),
                direction: (string) ($line['direction'] ?? 'credit'),
                amountMinor: isset($line['amount_minor']) ? (int) $line['amount_minor'] : 0,
                matchStatus: (string) ($line['match_status'] ?? 'matched'),
            );
        }

        return new AifinaListBankStatementsOutput(lines: $lines);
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
            activeRoleCapabilities: ['aifina.bank.view'],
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
