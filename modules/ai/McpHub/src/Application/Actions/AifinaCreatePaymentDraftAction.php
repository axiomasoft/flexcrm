<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Actions;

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
     * @param ?Closure(): int $monotonicClock
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
        private ?Closure $monotonicClock = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        AifinaCreatePaymentDraftInput $input,
        OperationContext $ctx,
    ): AifinaCreatePaymentDraftOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = $this->monotonicClock !== null ? (int) ($this->monotonicClock)() : (int) hrtime(true);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, max(0, $nowNs), $ctx->idempotencyKey);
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
