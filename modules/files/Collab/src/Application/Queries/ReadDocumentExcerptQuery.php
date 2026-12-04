<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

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
 * MCP `office_read_document_excerpt` — reads up to 4000 tokens and issues a 900s AEAD `read_token`.
 */
#[Operation(
    id: 'collab.documents.read_excerpt',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Read a document excerpt (<= 4000 tokens) and issue a 900s AEAD read_token.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/collab/documents/{nodeId}/excerpt')]
#[ExposeWire(
    path: '/internal/v1/collab/documents/read-excerpt',
    allowedCallers: ['files', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'office_read_document_excerpt',
    description: 'Read a collaborative document excerpt (max 4000 tokens) with a 900s AEAD read_token.',
    readOnlyHint: true,
)]
#[RequiresPermission('collab.document.view')]
#[RequiresEntitlement(featureKey: 'collab.core.enabled', appSlot: 'addon:collab')]
final readonly class ReadDocumentExcerptQuery
{
    public const int MAX_TOKENS = 4000;
    public const int MAX_READ_TOKEN_TTL_SECONDS = 900;

    /**
     * @param Closure(string, string, string, ?string, OperationContext): ?array<string, mixed> $excerptReader
     * @param ?Closure(): int $clockSeconds
     * @param ?Closure(): bool $isTransactionOpen
     */
    public function __construct(
        private Closure $excerptReader,
        private string $aeadKey = '',
        private ?Closure $isTransactionOpen = null,
        private ?Closure $clockSeconds = null,
    ) {}

    #[\NoDiscard]
    public function execute(ReadDocumentExcerptInput $input, OperationContext $ctx): ReadDocumentExcerptOutput
    {
        if ($this->isTransactionOpen !== null && ($this->isTransactionOpen)()) {
            throw CollabProblems::fromCode('transaction_active_during_io', 503, retryable: true, detail: 'S04 violation: excerpt read requires idle DB connection.');
        }

        if (! PermissionScope::isUuid($input->nodeId)) {
            throw CollabProblems::validation('Valid nodeId UUID is required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403);
        $data = ($this->excerptReader)(
            $ctx->accountId->value,
            $companyId,
            strtolower($input->nodeId),
            $input->blockId,
            $ctx,
        );

        if ($data === null) {
            throw CollabProblems::fromCode('document_not_found', 404, detail: 'Collaborative document not found.');
        }

        $excerpt = (string) ($data['excerpt'] ?? '');
        $maxChars = self::MAX_TOKENS * 4;
        if (mb_strlen($excerpt, 'UTF-8') > $maxChars) {
            $excerpt = mb_substr($excerpt, 0, $maxChars, 'UTF-8');
        }

        $revisionId = (string) ($data['revision_id'] ?? '00000000-0000-7000-8000-000000000001');
        $ttl = min(self::MAX_READ_TOKEN_TTL_SECONDS, max(1, (int) ($data['ttl_seconds'] ?? self::MAX_READ_TOKEN_TTL_SECONDS)));
        $now = $this->clockSeconds !== null ? ($this->clockSeconds)() : time();

        $token = GetDocumentReadSnapshotQuery::sealReadToken(
            key: $this->aeadKey,
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            actorUserId: $ctx->actorUserId->value,
            nodeId: strtolower($input->nodeId),
            revisionId: $revisionId,
            issuedAt: $now,
            ttlSeconds: $ttl,
            pvDigest: (string) ($data['pv_digest'] ?? 'v1'),
        );

        return new ReadDocumentExcerptOutput(
            nodeId: strtolower($input->nodeId),
            excerpt: $excerpt,
            readToken: $token,
            expiresAt: gmdate('Y-m-d\TH:i:s\Z', $now + $ttl),
            revisionId: $revisionId,
            estimatedTokens: (int) ceil(mb_strlen($excerpt, 'UTF-8') / 4),
        );
    }
}

final readonly class ReadDocumentExcerptInput
{
    public function __construct(
        public string $nodeId,
        public ?string $blockId = null,
    ) {}
}

final readonly class ReadDocumentExcerptOutput
{
    public function __construct(
        public string $nodeId,
        public string $excerpt,
        public string $readToken,
        public string $expiresAt,
        public string $revisionId,
        public int $estimatedTokens,
    ) {}
}
