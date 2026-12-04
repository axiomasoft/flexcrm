<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Actions;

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

final readonly class AifinaCreatePaymentDraftInput
{
    public function __construct(
        public string $counterpartyRef,
        public int $amountMinor,
        public string $vatRateCode,
        public string $paymentPurpose,
        public string $dueDate,
    ) {}
}

final readonly class AifinaCreatePaymentDraftOutput
{
    public function __construct(
        public string $status,
        public ?string $paymentDraftId = null,
        public ?string $confirmationGateId = null,
        public ?string $payloadJcsHash = null,
    ) {}
}

#[Operation(
    id: 'aifina.payment.create_draft',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: false,
    summary: 'Create unsigned payment order draft in iFina via Proxyma MCP seam under 2-phase HITL ConfirmationGate',
)]
#[ExposeMcp(
    name: 'aifina_create_payment_draft',
    description: 'Create an unsigned payment order draft in iFina gated by 2-phase HITL ConfirmationGate.',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: true,
    openWorldHint: true,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'aifina.core.enabled', appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission('aifina.payment.create')]
final readonly class AifinaCreatePaymentDraftAction
{
    public const string TOOL_NAME = 'aifina_create_payment_draft';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        AifinaCreatePaymentDraftInput $input,
        OperationContext $ctx,
    ): AifinaCreatePaymentDraftOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = max(0, $ctx->deadlineMonotonicNs - 2_000_000_000);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, $nowNs, $ctx->idempotencyKey);
    }

    #[\NoDiscard]
    public function executeWithScope(
        AifinaCreatePaymentDraftInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        ?string $approvalTicket = null,
    ): AifinaCreatePaymentDraftOutput {
        $result = $this->executor->execute(
            scope: $scope,
            toolName: self::TOOL_NAME,
            rawArguments: [
                'counterparty_ref' => $input->counterpartyRef,
                'amount_minor' => $input->amountMinor,
                'vat_rate_code' => $input->vatRateCode,
                'payment_purpose' => $input->paymentPurpose,
                'due_date' => $input->dueDate,
            ],
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $nowMonotonicNs,
            approvalTicket: $approvalTicket,
        );

        /** @var array<string, mixed> $content */
        $content = is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : [];

        return new AifinaCreatePaymentDraftOutput(
            status: (string) ($content['status'] ?? 'committed'),
            paymentDraftId: isset($content['payment_draft_id']) && is_string($content['payment_draft_id'])
                ? $content['payment_draft_id']
                : null,
            confirmationGateId: isset($content['gate_id']) && is_string($content['gate_id'])
                ? $content['gate_id']
                : null,
            payloadJcsHash: isset($content['payload_jcs_hash']) && is_string($content['payload_jcs_hash'])
                ? $content['payload_jcs_hash']
                : null,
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
            activeRoleCapabilities: ['aifina.payment.create'],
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
