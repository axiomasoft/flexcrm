<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application\Queries;

use Closure;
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

final readonly class SearchKnowledgeChunksInput
{
    public function __construct(
        public string $query,
        public int $topK = 10,
        public string $coarsePartitionKey = 'default',
        public ?string $folderLtree = null,
    ) {}
}

final readonly class SearchKnowledgeChunksOutput
{
    /**
     * @param list<array{
     *   chunk_id: string,
     *   document_id: string,
     *   binding_id: string,
     *   source_system: string,
     *   source_entity_id: string,
     *   acl_epoch: int,
     *   snippet: string,
     *   taint_level: string
     * }> $chunks
     * @param list<array{phase: string, chunk_id: string, taint_level: string, text: string}> $groundedBlocks
     */
    public function __construct(
        public array $chunks,
        public array $groundedBlocks,
        public int $excludedCount,
        public ?string $taintLevel,
    ) {}
}

#[Operation(
    id: 'knowledge.chunks.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Search KnowKit halfvec(1024) HNSW chunks with SQL pre-filter and Zero-Lag Batch Wire ACL (knowledge.search)',
)]
#[ExposeMcp(
    name: 'knowledge_search',
    description: 'Search authorized KnowKit chunks using halfvec(1024) HNSW and Zero-Lag Batch Wire ACL.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: true,
)]
#[ExposeWire(
    path: '/internal/v1/knowledge/chunks/search',
    allowedCallers: ['ai', 'crm'],
    mutation: false,
)]
#[RequiresEntitlement(featureKey: 'ai.rag.enabled', appSlot: 'plan:base')]
#[RequiresPermission('knowledge.chunk.view')]
final readonly class SearchKnowledgeChunksQuery
{
    private const string PHP86_SAFE_TRIM_MASK = " \n\r\t\v";

    /**
     * @param Closure(string, OperationContext): list<float|int> $queryEmbedder
     *        Encodes query string into a 1024-dimensional embedding vector.
     */
    public function __construct(
        private HalfvecHnswSearchRepository $repository,
        private WireAclBatchEvaluator $aclEvaluator,
        private GroundedAnswerService $groundedAnswerService,
        private Closure $queryEmbedder,
    ) {}

    #[\NoDiscard]
    public function execute(SearchKnowledgeChunksInput $input, OperationContext $ctx): SearchKnowledgeChunksOutput
    {
        $query = trim($input->query, self::PHP86_SAFE_TRIM_MASK);
        if ($query === '' || strlen($query) > 1024) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.invalid_search_query',
                detail: 'Search query must be between 1 and 1024 bytes.',
                httpStatusOverride: 422,
            );
        }

        if ($input->topK < 1 || $input->topK > HalfvecHnswSearchRepository::PREFILTER_TOP_K) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.invalid_top_k',
                detail: sprintf('top_k must be within 1..%d.', HalfvecHnswSearchRepository::PREFILTER_TOP_K),
                httpStatusOverride: 422,
            );
        }

        $companyId = $ctx->activeCompanyId?->value;
        if ($companyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'knowledge.company_scope_required',
                detail: 'Active company scope is required for KnowKit chunk search (S11).',
                httpStatusOverride: 403,
            );
        }

        $embedding = ($this->queryEmbedder)($query, $ctx);
        $candidates = $this->repository->searchTopCandidates(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            coarsePartitionKey: $input->coarsePartitionKey,
            embedding: $embedding,
            limit: HalfvecHnswSearchRepository::PREFILTER_TOP_K,
            folderLtree: $input->folderLtree,
        );

        // Zero-Lag Batch Wire ACL on top-40 candidates BEFORE GroundedAnswerService sees any snippet
        $decisions = $this->aclEvaluator->evaluate($ctx, $candidates);
        $grounded = $this->groundedAnswerService->buildGroundedContext(
            companyId: $companyId,
            candidates: $candidates,
            aclDecisions: $decisions,
            topK: $input->topK,
        );

        return new SearchKnowledgeChunksOutput(
            chunks: $grounded['authorized_chunks'],
            groundedBlocks: $grounded['grounded_blocks'],
            excludedCount: $grounded['excluded_count'],
            taintLevel: $grounded['taint_level'],
        );
    }
}
