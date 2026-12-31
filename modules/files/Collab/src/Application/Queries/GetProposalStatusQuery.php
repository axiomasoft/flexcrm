<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

use Closure;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

/**
 * MCP `office_get_proposal_status` (`S04`:280) — reads proposal state, OCC revision marker, and anchor health.
 */
#[Operation(
    id: 'collab.proposals.get_status',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Read the state of an authorized proposal and its optimistic concurrency marker.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/collab/proposals/{proposalId}')]
#[ExposeWire(
    path: '/internal/v1/collab/proposals/get-status',
    allowedCallers: ['files', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'office_get_proposal_status',
    description: 'Read the state of an authorized proposal and its optimistic concurrency marker.',
    readOnlyHint: true,
)]
#[RequiresPermission('collab.document.view')]
#[RequiresEntitlement(featureKey: 'collab.core.enabled', appSlot: 'addon:collab')]
final readonly class GetProposalStatusQuery
{
    /**
     * @param Closure(string, string, string, string): ?array<string, mixed> $statusReader
     */
    public function __construct(private Closure $statusReader) {}

    #[\NoDiscard]
    public function execute(GetProposalStatusInput $input, OperationContext $ctx): GetProposalStatusOutput
    {
        if (! PermissionScope::isUuid($input->nodeId) || ! PermissionScope::isUuid($input->proposalId)) {
            throw CollabProblems::validation('Valid nodeId and proposalId UUIDs are required.');
        }

        $companyId = $ctx->activeScopeId?->value ?? throw CollabProblems::fromCode('scope_required', 403);
        $proposal = ($this->statusReader)(
            $ctx->accountId->value,
            $companyId,
            strtolower($input->nodeId),
            strtolower($input->proposalId),
        );

        if ($proposal === null) {
            throw CollabProblems::fromCode('proposal_not_found', 404, detail: 'Document proposal not found.');
        }

        return new GetProposalStatusOutput(
            nodeId: strtolower($input->nodeId),
            proposalId: strtolower($input->proposalId),
            status: (string) ($proposal['status'] ?? 'open'),
            occRevisionId: (string) ($proposal['occ_revision_id'] ?? ''),
            anchorStatus: (string) ($proposal['anchor_status'] ?? 'active'),
        );
    }
}

final readonly class GetProposalStatusInput
{
    public function __construct(
        public string $nodeId,
        public string $proposalId,
    ) {}
}

final readonly class GetProposalStatusOutput
{
    public function __construct(
        public string $nodeId,
        public string $proposalId,
        public string $status,
        public string $occRevisionId,
        public string $anchorStatus,
    ) {}
}
