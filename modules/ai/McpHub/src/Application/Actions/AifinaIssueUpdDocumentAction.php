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

final readonly class AifinaIssueUpdDocumentInput
{
    public function __construct(
        public string $sourceBasisRef,
        public int $updStatusCode,
        public int $totalWithVatMinor,
    ) {}
}

final readonly class AifinaIssueUpdDocumentOutput
{
    public function __construct(
        public string $status,
        public ?string $updDocumentId = null,
        public ?string $confirmationGateId = null,
        public ?string $payloadJcsHash = null,
    ) {}
}

#[Operation(
    id: 'aifina.upd.issue_document',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: false,
    summary: 'Issue statutory UPD 5.03 document in iFina via Proxyma MCP seam under 2-phase HITL ConfirmationGate',
)]
#[ExposeMcp(
    name: 'aifina_issue_upd_document',
    description: 'Issue a statutory UPD 5.03 universal transfer document in iFina via 2-phase HITL.',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: true,
    openWorldHint: true,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'aifina.upd.enabled', appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission('aifina.upd.issue')]
final readonly class AifinaIssueUpdDocumentAction
{
    public const string TOOL_NAME = 'aifina_issue_upd_document';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        AifinaIssueUpdDocumentInput $input,
        OperationContext $ctx,
    ): AifinaIssueUpdDocumentOutput {
        $scope = $this->resolveScope($ctx);
        $nowNs = max(0, $ctx->deadlineMonotonicNs - 2_000_000_000);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, $nowNs, $ctx->idempotencyKey);
    }

    #[\NoDiscard]
    public function executeWithScope(
        AifinaIssueUpdDocumentInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
        ?string $approvalTicket = null,
    ): AifinaIssueUpdDocumentOutput {
        $result = $this->executor->execute(
            scope: $scope,
            toolName: self::TOOL_NAME,
            rawArguments: [
                'source_basis_ref' => $input->sourceBasisRef,
                'upd_status_code' => $input->updStatusCode,
                'total_with_vat_minor' => $input->totalWithVatMinor,
            ],
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $nowMonotonicNs,
            approvalTicket: $approvalTicket,
        );

        /** @var array<string, mixed> $content */
        $content = is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : [];

        return new AifinaIssueUpdDocumentOutput(
            status: (string) ($content['status'] ?? 'issued'),
            updDocumentId: isset($content['upd_document_id']) && is_string($content['upd_document_id'])
                ? $content['upd_document_id']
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
            accountTariffFeatures: ['aifina.upd.enabled'],
            userAppSeats: $seats,
            activeRoleCapabilities: ['aifina.upd.issue'],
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
