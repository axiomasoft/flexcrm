<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application\Actions;

use Closure;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\ConfirmationGate;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;

final readonly class PurgeSubjectKnowledgeInput
{
    public function __construct(
        public string $subjectContactId,
        public string $destructionReason = '152fz_subject_erasure_request',
        public ?string $approvalTicket = null,
        public ?string $gateId = null,
        public ?string $rawArgumentsJson = null,
    ) {}
}

final readonly class PurgeSubjectKnowledgeOutput
{
    /**
     * @param list<string> $destroyedCategories
     */
    public function __construct(
        public string $status,
        public string $subjectContactId,
        public int $purgedBindingsCount,
        public int $purgedKnkChunksCount,
        public int $purgedAgtRowsCount,
        public int $purgedPiiMapRowsCount,
        public bool $piiMapTablePresent,
        public array $destroyedCategories,
        public ?string $erasureJournalId = null,
        public ?string $gateId = null,
        public ?string $payloadJcsHash = null,
    ) {}
}

#[Operation(
    id: 'knowledge.subjects.purge',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_30D,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: false,
    summary: 'Purge subject knowledge across ai_knk, ai_agt, and ai.ai_pii_map via GIN subject_contact_ids under HITL and record RKN #179 act',
)]
#[ExposeMcp(
    name: 'knowledge_purge_subject',
    description: 'Purge all RAG chunks, agent memory, and PII tokens for a subject contact under 2-phase HITL ConfirmationGate (152-FZ).',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: false,
)]
#[ExposeWire(
    path: '/internal/v1/knowledge/subjects/purge',
    allowedCallers: ['ai', 'crm', 'feed'],
    mutation: true,
)]
#[RequiresEntitlement(featureKey: 'compliance.erasure.enabled', appSlot: 'plan:base')]
#[RequiresPermission('knowledge.erasure.execute')]
final readonly class PurgeSubjectKnowledgeAction
{
    public const string MCP_TOOL_NAME = 'knowledge_purge_subject';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param Closure(string, string, string, string, array<string, mixed>, string): array<string, mixed> $confirmationGateCreator
     * @param Closure(string, string, string, string): bool $confirmationGateVerifier
     * @param Closure(string, string, string): bool $replayDeduplicator
     *        Atomically claims `(companyId, operationId, payloadJcsHash)` BEFORE executing destructive purge (`S01`).
     * @param Closure(string, string, string, string): array{
     *   purged_bindings: int,
     *   purged_knk_chunks: int,
     *   purged_agt_rows: int,
     *   purged_pii_rows: int,
     *   pii_table_present: bool,
     *   destroyed_categories: list<string>
     * } $subjectPurger
     *        Locates documents by GIN `ai.ai_rag_source_bindings.subject_contact_ids` and purges `ai_knk`, `ai_agt`, `ai.ai_pii_map` (if present).
     * @param Closure(array<string, mixed>): string $erasureJournalWriter
     *        Inserts immutable RKN Order #179 erasure act into `ai.ai_pii_erasure_journal` and returns journal row ID.
     */
    public function __construct(
        private Closure $confirmationGateCreator,
        private Closure $confirmationGateVerifier,
        private Closure $replayDeduplicator,
        private Closure $subjectPurger,
        private Closure $erasureJournalWriter,
    ) {}

    #[\NoDiscard]
    public function execute(PurgeSubjectKnowledgeInput $input, OperationContext $ctx): PurgeSubjectKnowledgeOutput
    {
        if ($input->rawArgumentsJson !== null) {
            try {
                $_ = StreamingJsonLexer::scan($input->rawArgumentsJson, zeroFloat: true);
            } catch (DuplicateJsonKeyException|JsonException $e) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'knowledge.invalid_json_arguments',
                    detail: 'Rejected duplicate or malformed JSON keys in purge arguments (S02).',
                    httpStatusOverride: 400,
                    previous: $e,
                );
            }
        }

        $subjectId = strtolower(ConfirmationGate::trimSafe($input->subjectContactId));
        if (preg_match(self::UUID_PATTERN, $subjectId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.invalid_subject_contact_id',
                detail: 'subject_contact_id must be a valid UUID.',
                httpStatusOverride: 422,
            );
        }

        $reason = ConfirmationGate::trimSafe($input->destructionReason);
        if ($reason === '') {
            $reason = '152fz_subject_erasure_request';
        }

        $companyId = $ctx->activeCompanyId?->value;
        if ($companyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'knowledge.company_scope_required',
                detail: 'Active company scope is required for 152-FZ subject purge (S11).',
                httpStatusOverride: 403,
            );
        }

        $accountId = $ctx->accountId->value;
        $canonicalArgs = [
            'destruction_reason' => $reason,
            'subject_contact_id' => $subjectId,
        ];
        $expectedAt1Hash = ConfirmationGate::computePayloadJcsHash(
            accountId: $accountId,
            companyId: $companyId,
            tool: self::MCP_TOOL_NAME,
            args: $canonicalArgs,
            entityId: $subjectId,
            expectedVersion: null,
            rawArgsJson: $input->rawArgumentsJson,
        );

        // CF-19: NEVER conflate $ctx->idempotencyKey with ConfirmationGate approvalTicket
        if ($input->approvalTicket === null || $input->approvalTicket === '') {
            $gate = ($this->confirmationGateCreator)(
                $accountId,
                $companyId,
                $ctx->actorUserId->value,
                self::MCP_TOOL_NAME,
                $canonicalArgs,
                $expectedAt1Hash,
            );

            return new PurgeSubjectKnowledgeOutput(
                status: 'awaiting_human_approval',
                subjectContactId: $subjectId,
                purgedBindingsCount: 0,
                purgedKnkChunksCount: 0,
                purgedAgtRowsCount: 0,
                purgedPiiMapRowsCount: 0,
                piiMapTablePresent: false,
                destroyedCategories: [],
                gateId: is_string($gate['gate_id'] ?? null) ? $gate['gate_id'] : null,
                payloadJcsHash: is_string($gate['payload_jcs_hash'] ?? null) ? $gate['payload_jcs_hash'] : $expectedAt1Hash,
            );
        }

        if (! hash_equals($expectedAt1Hash, $input->approvalTicket)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'knowledge.confirmation_gate_invalid',
                detail: 'Submitted approvalTicket does not match RFC 8785 JCS SHA-256 hash of (knowledge_purge_subject, arguments).',
                httpStatusOverride: 403,
            );
        }

        $gateId = $input->gateId !== null ? ConfirmationGate::trimSafe($input->gateId) : '';
        if ($gateId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'knowledge.confirmation_gate_required',
                detail: 'Confirmed gate_id is required alongside approvalTicket for knowledge_purge_subject.',
                httpStatusOverride: 403,
            );
        }

        if (! ($this->confirmationGateVerifier)($accountId, $companyId, $gateId, $input->approvalTicket)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'knowledge.confirmation_gate_invalid',
                detail: sprintf('ConfirmationGate "%s" approval verification failed.', $gateId),
                httpStatusOverride: 403,
            );
        }

        // S01: Atomically deduplicate operation replay BEFORE executing destructive purge
        $replayKey = $ctx->idempotencyKey ?? $ctx->operationId->value;
        if (! ($this->replayDeduplicator)($companyId, $replayKey, $expectedAt1Hash)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'knowledge.purge_replay_detected',
                detail: 'Subject knowledge purge operation was already executed or claimed.',
                httpStatusOverride: 409,
            );
        }

        $purgeResult = ($this->subjectPurger)($accountId, $companyId, $subjectId, $reason);

        $totalDestroyed = $purgeResult['purged_knk_chunks']
            + $purgeResult['purged_agt_rows']
            + $purgeResult['purged_pii_rows'];

        $journalId = ($this->erasureJournalWriter)([
            'company_id' => $companyId,
            'subject_identifier_ref' => 'contact:'.$subjectId,
            'destroyed_categories' => $purgeResult['destroyed_categories'],
            'destruction_reason' => $reason,
            'destroyed_rows_count' => $totalDestroyed,
            'commission_act_ref' => 'gate:'.$gateId,
        ]);

        return new PurgeSubjectKnowledgeOutput(
            status: 'completed',
            subjectContactId: $subjectId,
            purgedBindingsCount: $purgeResult['purged_bindings'],
            purgedKnkChunksCount: $purgeResult['purged_knk_chunks'],
            purgedAgtRowsCount: $purgeResult['purged_agt_rows'],
            purgedPiiMapRowsCount: $purgeResult['purged_pii_rows'],
            piiMapTablePresent: $purgeResult['pii_table_present'],
            destroyedCategories: $purgeResult['destroyed_categories'],
            erasureJournalId: $journalId,
            gateId: $gateId,
            payloadJcsHash: $expectedAt1Hash,
        );
    }
}
