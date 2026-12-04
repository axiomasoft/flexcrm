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
 * MCP `office_describe_document` — returns document headings, `revision_id`, and suggestions counter.
 */
#[Operation(
    id: 'collab.documents.describe',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Describe a collaborative document structure, revision_id, and suggestions counter.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/collab/documents/{nodeId}/describe')]
#[ExposeWire(
    path: '/internal/v1/collab/documents/describe',
    allowedCallers: ['files', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'office_describe_document',
    description: 'Describe a visible collaborative document: headings, revision_id, and open suggestions count.',
    readOnlyHint: true,
)]
#[RequiresPermission('collab.document.view')]
#[RequiresEntitlement(featureKey: 'collab.core.enabled', appSlot: 'addon:collab')]
final readonly class DescribeDocumentQuery
{
    /**
     * @param Closure(string, string, string, OperationContext): ?array<string, mixed> $descriptorLoader
     */
    public function __construct(private Closure $descriptorLoader) {}

    #[\NoDiscard]
    public function execute(DescribeDocumentInput $input, OperationContext $ctx): DescribeDocumentOutput
    {
        if (! PermissionScope::isUuid($input->nodeId)) {
            throw CollabProblems::validation('Valid nodeId UUID is required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403);
        $doc = ($this->descriptorLoader)($ctx->accountId->value, $companyId, strtolower($input->nodeId), $ctx);

        if ($doc === null) {
            throw CollabProblems::fromCode('document_not_found', 404, detail: 'Collaborative document not found.');
        }

        /** @var list<array{block_id: string, level: int, title: string}> $headings */
        $headings = is_array($doc['headings'] ?? null) ? array_values($doc['headings']) : [];

        return new DescribeDocumentOutput(
            nodeId: strtolower($input->nodeId),
            revisionId: (string) ($doc['revision_id'] ?? ''),
            headings: $headings,
            suggestionsCount: max(0, (int) ($doc['suggestions_count'] ?? 0)),
            legalHoldActive: (bool) ($doc['legal_hold_active'] ?? false),
        );
    }
}

final readonly class DescribeDocumentInput
{
    public function __construct(public string $nodeId) {}
}

final readonly class DescribeDocumentOutput
{
    /**
     * @param list<array{block_id: string, level: int, title: string}> $headings
     */
    public function __construct(
        public string $nodeId,
        public string $revisionId,
        public array $headings,
        public int $suggestionsCount,
        public bool $legalHoldActive = false,
    ) {}
}
