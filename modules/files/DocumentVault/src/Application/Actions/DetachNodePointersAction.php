<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmNodeDeletionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Detaches owner-cell blob pointers (`Wire #2`, `files.nodes.detach_pointers`), enforcing
 * `owner_cell === caller_service` and `402-ФЗ` LegalHold checks (`423 blocked_by_legal_hold`).
 */
#[Operation(
    id: 'files.nodes.detach_pointers',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Detach cell-owned blob pointers with caller cell verification and LegalHold enforcement.',
)]
// Sub-cell logical caller (verticals) maps to canonical macro-cell (crm) per ExposeWire::ALLOWED_CALLER_CELLS.
#[ExposeWire(
    path: '/internal/v1/files/nodes/detach-pointers',
    allowedCallers: ['messenger', 'feed', 'crm'],
    mutation: true,
)]
#[RequiresPermission('wire.files.detach_pointers')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class DetachNodePointersAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private NodeRepository $nodes,
        private ?FlexCrmNodeDeletionGuard $deletionGuard = null,
    ) {}

    #[\NoDiscard]
    public function execute(DetachNodePointersInput $input, OperationContext $ctx): DetachNodePointersOutput
    {
        if ($input->pointerIds === [] || count($input->pointerIds) > 500) {
            throw DocumentVaultProblems::fromCode('invalid_batch_size', 400, detail: 'pointerIds must contain 1..500 UUIDs.');
        }

        if (preg_match(self::UUID_PATTERN, $input->ownerEntityId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid ownerEntityId UUID is required.');
        }

        foreach ($input->pointerIds as $pointerId) {
            if (preg_match(self::UUID_PATTERN, $pointerId) !== 1) {
                throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Every pointerId must be a valid UUID.');
            }
        }

        if ($ctx->callerCell === null) {
            throw DocumentVaultProblems::fromCode(
                'caller_cell_forbidden',
                403,
                detail: 'Detach pointers requires a verified callerCell.',
            );
        }
        $callerCell = $ctx->callerCell;
        if ($input->ownerCell !== $callerCell) {
            throw DocumentVaultProblems::fromCode(
                'caller_cell_forbidden',
                403,
                detail: sprintf('Caller cell "%s" cannot detach pointers owned by "%s".', $callerCell, $input->ownerCell),
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);

        $existingNodes = $this->nodes->findManyByIds($ctx->accountId->value, $companyId, $input->pointerIds);
        foreach ($existingNodes as $node) {
            if (isset($node['owner_cell']) && $node['owner_cell'] !== $callerCell) {
                throw DocumentVaultProblems::fromCode(
                    'caller_cell_forbidden',
                    403,
                    detail: 'Target pointer belongs to another owning cell.',
                );
            }
            $nodeId = (string) ($node['id'] ?? $node['node_id'] ?? '');
            if ($nodeId !== '' && $this->nodes->hasActiveLegalHold($ctx->accountId->value, $companyId, $nodeId)) {
                throw DocumentVaultProblems::legalHoldLocked();
            }
            if ($this->deletionGuard !== null && $nodeId !== '' && isset($node['drive_id'])) {
                $this->deletionGuard->assertCanDelete($ctx->accountId->value, $companyId, (string) $node['drive_id'], [$nodeId]);
            }
        }

        foreach ($input->pointerIds as $pointerId) {
            if ($this->nodes->hasActiveLegalHold($ctx->accountId->value, $companyId, $pointerId)) {
                throw DocumentVaultProblems::legalHoldLocked();
            }
        }

        $detached = $this->nodes->detachPointers(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            ownerCell: $input->ownerCell,
            ownerEntityId: $input->ownerEntityId,
            pointerIds: $input->pointerIds,
        );

        return new DetachNodePointersOutput(
            detachedPointerIds: $detached,
            outboxEvent: 'files.node.trashed.v1',
        );
    }
}

final readonly class DetachNodePointersInput
{
    /**
     * @param list<string> $pointerIds
     */
    public function __construct(
        public string $ownerCell,
        public string $ownerEntityId,
        public array $pointerIds,
    ) {}
}

final readonly class DetachNodePointersOutput
{
    /**
     * @param list<string> $detachedPointerIds
     */
    public function __construct(
        public array $detachedPointerIds,
        public string $outboxEvent,
    ) {}
}
