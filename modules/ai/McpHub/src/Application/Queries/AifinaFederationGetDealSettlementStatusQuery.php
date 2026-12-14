<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Application\Services\AifinaFederationResponseVerifier;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;
use stdClass;

final readonly class AifinaFederationGetDealSettlementStatusInput
{
    public function __construct(
        public string $dealUuid,
    ) {}
}

final readonly class AifinaFederationGetDealSettlementStatusOutput
{
    public function __construct(
        public string $canonicalJcsJson,
        public string $dealUuid,
        public string $orgId,
        public string $currency,
        public string $settlementState,
        public string $invoicedMinor,
        public string $paidMinor,
        public string $outstandingMinor,
        public bool $advanceLockApplied,
        public string $asOfUtc,
        public ?string $advanceLockRate = null,
    ) {}
}

#[Operation(
    id: 'aifina.federation.get_deal_settlement_status',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Read F01 deal settlement status, ADVANCE_LOCK advances, and receivables from aiFina via lock-anchored Proxyma MCP seam',
)]
#[ExposeMcp(
    name: 'aifina_federation_get_deal_settlement_status',
    description: 'Чтение статуса оплаты счёта, авансов У.Е. `ADVANCE_LOCK` и дебиторки по `dealUuid`',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'aifina.core.enabled', appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission('treasury.calendar.read')]
final readonly class AifinaFederationGetDealSettlementStatusQuery
{
    public const string TOOL_NAME = AifinaFederationResponseVerifier::F01_REMOTE_NAME;
    public const string LOGICAL_NAME = AifinaFederationResponseVerifier::F01_LOGICAL_NAME;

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
        AifinaFederationGetDealSettlementStatusInput $input,
        OperationContext $ctx,
    ): AifinaFederationGetDealSettlementStatusOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = $this->monotonicClock !== null ? (int) ($this->monotonicClock)() : (int) hrtime(true);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, max(0, $nowNs));
    }

    #[\NoDiscard]
    public function executeWithScope(
        AifinaFederationGetDealSettlementStatusInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): AifinaFederationGetDealSettlementStatusOutput {
        $result = $this->executor->execute(
            scope: $scope,
            toolName: self::TOOL_NAME,
            rawArguments: ['dealUuid' => $input->dealUuid],
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $nowMonotonicNs,
        );

        $canonicalJcsJson = WireOperationMcpExecutor::extractSingleCanonicalText($result);
        if ($canonicalJcsJson === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_result_envelope',
                detail: 'Fail-closed: F01 executor did not return a single canonical JCS payload (never substitute zero debt).',
                httpStatusOverride: 502,
            );
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($canonicalJcsJson, false, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_invalid_json',
                detail: 'Fail-closed: unable to decode verified F01 canonical JCS payload.',
                httpStatusOverride: 502,
                previous: $exception,
            );
        }

        if (! $decoded instanceof stdClass
            || ! is_string($decoded->dealUuid ?? null)
            || ! is_string($decoded->orgId ?? null)
            || ! is_string($decoded->currency ?? null)
            || ! is_string($decoded->settlementState ?? null)
            || ! is_string($decoded->invoicedMinor ?? null)
            || ! is_string($decoded->paidMinor ?? null)
            || ! is_string($decoded->outstandingMinor ?? null)
            || ! is_bool($decoded->advanceLockApplied ?? null)
            || ! is_string($decoded->asOfUtc ?? null)
            || (property_exists($decoded, 'advanceLockRate') && $decoded->advanceLockRate !== null && ! is_string($decoded->advanceLockRate))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'aifina.f01_output_schema_violation',
                detail: 'Fail-closed: verified F01 payload is missing required typed fields (never substitute zero debt).',
                httpStatusOverride: 502,
            );
        }

        return new AifinaFederationGetDealSettlementStatusOutput(
            canonicalJcsJson: $canonicalJcsJson,
            dealUuid: $decoded->dealUuid,
            orgId: $decoded->orgId,
            currency: $decoded->currency,
            settlementState: $decoded->settlementState,
            invoicedMinor: $decoded->invoicedMinor,
            paidMinor: $decoded->paidMinor,
            outstandingMinor: $decoded->outstandingMinor,
            advanceLockApplied: $decoded->advanceLockApplied,
            asOfUtc: $decoded->asOfUtc,
            advanceLockRate: property_exists($decoded, 'advanceLockRate') && is_string($decoded->advanceLockRate)
                ? $decoded->advanceLockRate
                : null,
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

        if (! $ctx->hasLicensedAppSlot('app:accounting')) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.tariff_required',
                detail: 'OperationContext lacks verified licensed app slot "app:accounting" required for F01 execution (fail-closed S11).',
                httpStatusOverride: 403,
            );
        }

        $scope = ($this->scopeResolver)($ctx);
        if ($ctx->activeCompanyId === null
            || $ctx->activeRoleId === null
            || $scope->accountId !== $ctx->accountId->value
            || $scope->companyId !== $ctx->activeCompanyId->value
            || ! in_array($scope->companyId, $ctx->visibleCompanyIds, true)
            || $scope->actorId !== $ctx->actorUserId->value
            || $scope->activeRoleId !== $ctx->activeRoleId->value
            || $scope->policyEpoch !== $ctx->policyEpoch
            || array_diff($scope->accountTariffSlots, $ctx->licensedAppSlots) !== []) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'mcp.scope_context_mismatch',
                detail: 'Resolved FlexMcpScopeContext does not match OperationContext boundary identity, policy epoch, or verified licensed app slots.',
                httpStatusOverride: 403,
            );
        }

        return $scope;
    }
}
