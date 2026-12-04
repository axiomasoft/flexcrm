<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use Closure;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * MCP `office_commit_document_proposal` (`[HITL]`) — commits an approved document proposal
 * using a one-time server `clientID >= (1 << 33)`, records the command journal, and emits `files.revision.committed.v1`.
 */
#[Operation(
    id: 'collab.proposals.commit',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Commit an approved document proposal with one-time server clientID and HITL gate.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/collab/proposals/{proposalId}/commit')]
#[ExposeWire(
    path: '/internal/v1/collab/proposals/commit',
    allowedCallers: ['files', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'office_commit_document_proposal',
    description: 'Commit an approved document proposal using a one-time server clientID after human confirmation.',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('collab.document.commit')]
#[RequiresEntitlement(featureKey: 'collab.core.enabled', appSlot: 'addon:collab')]
final readonly class CommitDocumentProposalAction
{
    public const int SERVER_CLIENT_ID_BASE = 8_589_934_592; // 1 << 33
    private const string AT1_PATTERN = '/\Aat1:[A-Za-z0-9_.-]{4,124}\z/';

    /**
     * @param Closure(string, string, string): ?array<string, mixed> $proposalReader
     * @param Closure(array<string, mixed>): array{revision_id: string, journal_id: string} $commitExecutor
     * @param ?Closure(): int $serverClientSeq
     * @param ?Closure(): bool $isTransactionOpen
     * @param ?Closure(array{account_id: string, company_id: string, actor_user_id: string, proposal_id: string, digest: ?string, confirmation_token: string}, OperationContext): bool $approvalVerifier
     */
    public function __construct(
        private Closure $proposalReader,
        private Closure $commitExecutor,
        private ?Closure $serverClientSeq = null,
        private ?Closure $isTransactionOpen = null,
        private ?Closure $approvalVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(CommitDocumentProposalInput $input, OperationContext $ctx): CommitDocumentProposalOutput
    {
        if ($this->isTransactionOpen !== null && ($this->isTransactionOpen)()) {
            throw CollabProblems::fromCode('transaction_active_during_io', 503, retryable: true, detail: 'S04 violation: commit proposal hub RPC requires zero open DB transactions.');
        }

        if (! PermissionScope::isUuid($input->proposalId)) {
            throw CollabProblems::validation('Valid proposalId UUID is required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403);
        $this->assertHitlApproved($input, $ctx, $companyId);
        $proposal = ($this->proposalReader)($ctx->accountId->value, $companyId, strtolower($input->proposalId));

        if ($proposal === null) {
            throw CollabProblems::fromCode('proposal_not_found', 404, detail: 'Document proposal not found.');
        }

        if (($proposal['legal_hold_active'] ?? false) === true) {
            throw CollabProblems::fromCode('blocked_by_legal_hold', 423, detail: 'Active LegalHold blocks committing document proposals.');
        }

        $seq = $this->serverClientSeq !== null ? ($this->serverClientSeq)() : 1;
        $serverClientId = self::SERVER_CLIENT_ID_BASE + max(1, $seq);

        $committed = ($this->commitExecutor)([
            'account_id' => $ctx->accountId->value,
            'company_id' => $companyId,
            'node_id' => (string) ($proposal['node_id'] ?? ''),
            'proposal_id' => strtolower($input->proposalId),
            'actor_user_id' => $ctx->actorUserId->value,
            'server_client_id' => $serverClientId,
            'digest' => $input->digest,
        ]);

        return new CommitDocumentProposalOutput(
            proposalId: strtolower($input->proposalId),
            revisionId: $committed['revision_id'],
            journalId: $committed['journal_id'],
            serverClientId: $serverClientId,
            outboxEvent: 'files.revision.committed.v1',
        );
    }

    private function assertHitlApproved(CommitDocumentProposalInput $input, OperationContext $ctx, string $companyId): void
    {
        $token = $input->confirmationToken ?? $ctx->idempotencyKey;
        if ($token === null || preg_match(self::AT1_PATTERN, $token) !== 1) {
            throw CollabProblems::fromCode('confirmation_required', 428, detail: 'HITL confirmation gate (at1:) is required to commit a proposal.');
        }

        if ($this->approvalVerifier === null) {
            throw CollabProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'ApprovedCommandContextResolver approval verifier is required to commit a proposal.',
            );
        }

        $verified = ($this->approvalVerifier)([
            'account_id' => $ctx->accountId->value,
            'company_id' => $companyId,
            'actor_user_id' => $ctx->actorUserId->value,
            'proposal_id' => strtolower($input->proposalId),
            'digest' => $input->digest,
            'confirmation_token' => $token,
        ], $ctx);

        if (! $verified) {
            throw CollabProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'HITL confirmation token failed ApprovedCommandContextResolver verification.',
            );
        }
    }
}

final readonly class CommitDocumentProposalInput
{
    public function __construct(
        public string $proposalId,
        public ?string $digest = null,
        public ?string $confirmationToken = null,
    ) {}
}

final readonly class CommitDocumentProposalOutput
{
    public function __construct(
        public string $proposalId,
        public string $revisionId,
        public string $journalId,
        public int $serverClientId,
        public string $outboxEvent,
    ) {}
}
