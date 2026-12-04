<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\KnowledgeRag\Application\Services\GroundedAnswerService;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\HalfvecHnswSearchRepository;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\WireAclBatchEvaluator;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class DiscloseEvidenceInput
{
    /**
     * @param list<string> $chunkIds
     */
    public function __construct(
        public array $chunkIds,
    ) {}
}

final readonly class DiscloseEvidenceOutput
{
    /**
     * @param list<array{
     *   chunk_id: string,
     *   marker: string,
     *   snippet: string,
     *   taint_level: string
     * }> $disclosed
     * @param list<array{chunk_id: string, code: string}> $excluded
     */
    public function __construct(
        public string $status,
        public array $disclosed,
        public array $excluded,
    ) {}
}

#[Operation(
    id: 'knowledge.evidence.disclose',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Re-verify live Wire ACL on requested KnowKit chunks and silently exclude revoked items as EVIDENCE_NOT_FOUND',
)]
#[ExposeMcp(
    name: 'knowledge_disclose_evidence',
    description: 'Re-verify live ACL and disclose authorized evidence excerpts with silent exclusion on revocation.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: true,
)]
#[ExposeWire(
    path: '/internal/v1/knowledge/evidence/disclose',
    allowedCallers: ['ai'],
    mutation: false,
)]
#[RequiresEntitlement(featureKey: 'ai.rag.enabled', appSlot: 'plan:base')]
#[RequiresPermission('knowledge.chunk.view')]
final readonly class DiscloseEvidenceQuery
{
    public const string EVIDENCE_NOT_FOUND_CODE = 'EVIDENCE_NOT_FOUND';
    private const string PHP86_SAFE_TRIM_MASK = " \n\r\t\v";

    public function __construct(
        private HalfvecHnswSearchRepository $repository,
        private WireAclBatchEvaluator $aclEvaluator,
        private GroundedAnswerService $groundedAnswerService,
    ) {}

    #[\NoDiscard]
    public function execute(DiscloseEvidenceInput $input, OperationContext $ctx): DiscloseEvidenceOutput
    {
        if ($input->chunkIds === [] || count($input->chunkIds) > WireAclBatchEvaluator::MAX_BATCH_SIZE) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.invalid_evidence_batch',
                detail: sprintf('chunk_ids must contain 1..%d identifiers.', WireAclBatchEvaluator::MAX_BATCH_SIZE),
                httpStatusOverride: 422,
            );
        }

        $companyId = $ctx->activeCompanyId?->value;
        if ($companyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'knowledge.company_scope_required',
                detail: 'Active company scope is required for evidence disclosure (S11).',
                httpStatusOverride: 403,
            );
        }

        $requestedIds = [];
        foreach ($input->chunkIds as $rawId) {
            $trimmed = trim($rawId, self::PHP86_SAFE_TRIM_MASK);
            if ($trimmed === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'knowledge.invalid_chunk_id',
                    detail: 'chunk_id must be a non-empty identifier.',
                    httpStatusOverride: 422,
                );
            }
            $requestedIds[$trimmed] = $trimmed;
        }
        $uniqueIds = array_values($requestedIds);

        $rows = $this->repository->fetchCurrentBindings($ctx->accountId->value, $companyId, $uniqueIds);
        $rowsById = [];
        foreach ($rows as $row) {
            $id = (string) ($row['chunk_id'] ?? '');
            if ($id !== '') {
                $rowsById[$id] = $row;
            }
        }

        // Live 0ms-lag Wire ACL re-verification at disclosure time (never relies on stale search-time ACL)
        $decisions = $this->aclEvaluator->evaluate($ctx, array_values($rowsById));

        $authorizedCandidates = [];
        $excluded = [];
        foreach ($uniqueIds as $chunkId) {
            $row = $rowsById[$chunkId] ?? null;
            if ($row === null || ($row['is_tombstoned'] ?? false) === true || ($decisions[$chunkId] ?? false) !== true) {
                // Anti-oracle silent exclusion: revoked & nonexistent items both resolve identically to EVIDENCE_NOT_FOUND
                $excluded[] = [
                    'chunk_id' => $chunkId,
                    'code' => self::EVIDENCE_NOT_FOUND_CODE,
                ];
                continue;
            }
            $authorizedCandidates[] = $row;
        }

        $disclosed = [];
        if ($authorizedCandidates !== []) {
            $grounded = $this->groundedAnswerService->buildGroundedContext(
                companyId: $companyId,
                candidates: $authorizedCandidates,
                aclDecisions: $decisions,
                topK: count($authorizedCandidates),
            );
            foreach ($grounded['authorized_chunks'] as $idx => $chunk) {
                $disclosed[] = [
                    'chunk_id' => $chunk['chunk_id'],
                    'marker' => '@@ATOM_'.($idx + 1).'@@',
                    'snippet' => $chunk['snippet'],
                    'taint_level' => $chunk['taint_level'],
                ];
            }
        }

        $status = $disclosed === [] ? self::EVIDENCE_NOT_FOUND_CODE : ($excluded === [] ? 'OK' : 'PARTIAL');

        return new DiscloseEvidenceOutput(
            status: $status,
            disclosed: $disclosed,
            excluded: $excluded,
        );
    }
}
