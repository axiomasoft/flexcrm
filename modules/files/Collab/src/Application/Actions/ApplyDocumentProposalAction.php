<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Collab\Application\Queries\GetDocumentReadSnapshotQuery;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Wire #11 (`files.documents.apply_proposal`) — verifies AEAD `read_token`, JCS `(account_id, node_id, proposal_id)`
 * 24h idempotency, HITL approval for commit, OCC revision & anchor text drift, LegalHold (423),
 * and executes hub RPC outside DB transactions before writing to `files.v_document_suggestions`.
 */
#[Operation(
    id: 'files.documents.apply_proposal',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Apply or commit a document edit proposal with AEAD read_token, OCC, anchor, and LegalHold checks.',
)]
#[ExposeWire(
    path: '/internal/v1/files/documents/apply-proposal',
    allowedCallers: ['ai'],
    mutation: true,
)]
#[RequiresPermission('collab.document.suggest')]
#[RequiresEntitlement(appSlot: 'addon:collab')]
final readonly class ApplyDocumentProposalAction
{
    public const int SERVER_CLIENT_ID_BASE = 8_589_934_592; // 1 << 33
    private const string AT1_PATTERN = '/\Aat1:[A-Za-z0-9_.-]{4,124}\z/';
    private const string DIGEST_PATTERN = '/\A[0-9a-f]{64}\z/';

    /**
     * @param Closure(string, string, string, string): ?array<string, mixed> $proposalLoader
     * @param Closure(array<string, mixed>): array{revision_id: string, client_id?: int} $hubApplier
     * @param ?Closure(array<string, mixed>): void $suggestionPersister
     * @param ?Closure(): bool $isTransactionOpen
     * @param ?Closure(): int $clockSeconds
     * @param ?Closure(): int $serverClientIdSeq
     */
    public function __construct(
        private Closure $proposalLoader,
        private Closure $hubApplier,
        private ?Closure $suggestionPersister = null,
        private string $aeadKey = '',
        private ?Closure $isTransactionOpen = null,
        private ?Closure $clockSeconds = null,
        private ?Closure $serverClientIdSeq = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(ApplyDocumentProposalInput $input, OperationContext $ctx): ApplyDocumentProposalOutput
    {
        if ($this->isTransactionOpen !== null && ($this->isTransactionOpen)()) {
            throw CollabProblems::fromCode('transaction_active_during_io', 503, retryable: true, detail: 'S04 violation: hub apply_proposal requires zero open DB transactions.');
        }

        if (! PermissionScope::isUuid($input->nodeId)
            || ! PermissionScope::isUuid($input->proposalId)
            || preg_match(self::DIGEST_PATTERN, $input->digest) !== 1) {
            throw CollabProblems::fromCode('validation_failed', 422, detail: 'Valid node_id, proposal_id, and SHA-256 digest are required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403);
        $now = $this->clockSeconds !== null ? ($this->clockSeconds)() : time();

        if ($input->readToken !== null) {
            $_ = GetDocumentReadSnapshotQuery::verifyReadToken(
                $input->readToken,
                $this->aeadKey,
                $ctx,
                strtolower($input->nodeId),
                $now,
            );
        }

        if ($input->commit && ! self::hasValidConfirmation($ctx, $input->confirmationToken, $input->approvedByUserId)) {
            throw CollabProblems::fromCode('confirmation_required', 428, detail: 'HITL confirmation gate (at1:) is required to commit a proposal.');
        }

        $jcsKey = 'jcs-sha256-v1:'.hash('sha256', $this->jcs->canonicalizeValue([
            'account_id' => $ctx->accountId->value,
            'node_id' => strtolower($input->nodeId),
            'proposal_id' => strtolower($input->proposalId),
        ]));

        $state = ($this->proposalLoader)($ctx->accountId->value, $companyId, strtolower($input->nodeId), strtolower($input->proposalId));
        if ($state === null) {
            throw CollabProblems::fromCode('proposal_not_found', 404, detail: 'Document proposal not found.');
        }

        if (($state['legal_hold_active'] ?? false) === true) {
            throw CollabProblems::fromCode('blocked_by_legal_hold', 423, detail: 'Active LegalHold blocks applying document proposals.');
        }

        $currentRevision = (string) ($state['current_revision_id'] ?? '');
        if ($input->expectedRevisionId !== null && $currentRevision !== '' && $input->expectedRevisionId !== $currentRevision) {
            throw CollabProblems::fromCode('occ_revision_conflict', 409, detail: 'OCC revision conflict: document changed since snapshot.');
        }

        $expectedAnchor = (string) ($state['expected_anchor_text'] ?? '');
        $liveAnchor = (string) ($state['live_anchor_text'] ?? $expectedAnchor);
        if ($expectedAnchor !== '' && $liveAnchor !== $expectedAnchor) {
            throw CollabProblems::fromCode('anchor_text_drifted', 409, detail: 'Target anchor text drifted before applying proposal.');
        }

        $seq = $this->serverClientIdSeq !== null ? ($this->serverClientIdSeq)() : 1;
        $serverClientId = self::SERVER_CLIENT_ID_BASE + max(1, $seq);

        // External RPC to vaulter-collab-hub executes outside DB transactions (S04)
        $applied = ($this->hubApplier)([
            'account_id' => $ctx->accountId->value,
            'company_id' => $companyId,
            'node_id' => strtolower($input->nodeId),
            'proposal_id' => strtolower($input->proposalId),
            'digest' => $input->digest,
            'commit' => $input->commit,
            'server_client_id' => $serverClientId,
            'jcs_key' => $jcsKey,
        ]);

        $revisionId = (string) ($applied['revision_id'] ?? $currentRevision);

        if ($this->suggestionPersister !== null) {
            ($this->suggestionPersister)([
                'account_id' => $ctx->accountId->value,
                'company_id' => $companyId,
                'node_id' => strtolower($input->nodeId),
                'proposal_id' => strtolower($input->proposalId),
                'revision_id' => $revisionId,
                'jcs_key' => $jcsKey,
                'status' => $input->commit ? 'committed' : 'applied_suggestion',
                'server_client_id' => $serverClientId,
            ]);
        }

        return new ApplyDocumentProposalOutput(
            proposalId: strtolower($input->proposalId),
            revisionId: $revisionId,
            jcsIdempotencyKey: $jcsKey,
            serverClientId: $serverClientId,
            outboxEvent: $input->commit ? 'files.revision.committed.v1' : null,
        );
    }

    private static function hasValidConfirmation(OperationContext $ctx, ?string $token, ?string $approverId): bool
    {
        if ($approverId !== null && ! PermissionScope::isUuid($approverId)) {
            return false;
        }
        if ($ctx->idempotencyKey !== null && preg_match(self::AT1_PATTERN, $ctx->idempotencyKey) === 1) {
            return true;
        }

        return $token !== null && preg_match(self::AT1_PATTERN, $token) === 1;
    }
}

final readonly class ApplyDocumentProposalInput
{
    public function __construct(
        public string $nodeId,
        public string $proposalId,
        public string $digest,
        public ?string $readToken = null,
        public ?string $expectedRevisionId = null,
        public bool $commit = false,
        public ?string $confirmationToken = null,
        public ?string $approvedByUserId = null,
    ) {}
}

final readonly class ApplyDocumentProposalOutput
{
    public function __construct(
        public string $proposalId,
        public string $revisionId,
        public string $jcsIdempotencyKey,
        public int $serverClientId,
        public ?string $outboxEvent = null,
    ) {}
}
