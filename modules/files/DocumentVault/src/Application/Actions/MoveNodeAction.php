<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmNodeDeletionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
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
 * Moves a node (`files.nodes.move`, MCP `files_move_node`), enforcing HITL ConfirmationGate (`at1:`)
 * and prohibiting cross-company transfers when an active `LegalHold` exists (`423 blocked_by_legal_hold`).
 */
#[Operation(
    id: 'files.nodes.move',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Move a Vault node to another folder/drive with HITL confirmation and LegalHold enforcement.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/nodes/{nodeId}/move')]
#[ExposeWire(
    path: '/internal/v1/files/nodes/move',
    allowedCallers: ['files', 'crm', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'files_move_node',
    description: 'Move a file or folder node to another folder or drive following human confirmation.',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('files.node.move')]
#[RequiresEntitlement(featureKey: 'files.core.enabled', appSlot: 'plan:base')]
final readonly class MoveNodeAction
{
    public const string OPERATION_ID = 'files.nodes.move';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param ?Closure(OperationContext, string, string, string): bool $confirmationVerifier
     */
    public function __construct(
        private NodeRepository $nodes,
        private DriveRepository $drives,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
        private ?FlexCrmNodeDeletionGuard $deletionGuard = null,
        private ?Closure $confirmationVerifier = null,
        private ?string $confirmationSecret = null,
    ) {}

    #[\NoDiscard]
    public function execute(MoveNodeInput $input, OperationContext $ctx): MoveNodeOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->nodeId) !== 1
            || preg_match(self::UUID_PATTERN, $input->targetDriveId) !== 1
            || ($input->targetParentId !== null && preg_match(self::UUID_PATTERN, $input->targetParentId) !== 1)) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid nodeId and targetDriveId UUIDs are required.');
        }

        $this->guard->assertConfirmationGate(
            ctx: $ctx,
            operationId: self::OPERATION_ID,
            payload: [
                'node_id' => strtolower($input->nodeId),
                'target_drive_id' => strtolower($input->targetDriveId),
                'target_parent_id' => $input->targetParentId !== null ? strtolower($input->targetParentId) : null,
                'new_name' => $input->newName,
            ],
            token: $input->confirmationToken,
            verifier: $this->confirmationVerifier,
            signingSecret: $this->confirmationSecret,
        );

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $node = $this->nodes->findById($ctx->accountId->value, $companyId, $input->nodeId);
        if ($node === null) {
            throw DocumentVaultProblems::fromCode('node_not_found', 404);
        }

        $sourceDrive = $this->drives->findById($ctx->accountId->value, $companyId, (string) $node['drive_id']);
        if ($sourceDrive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404, detail: 'Source drive not found.');
        }
        $this->guard->assertCanReadNode($node, $ctx, $sourceDrive, 'edit');

        $targetDrive = $this->drives->findById($ctx->accountId->value, $companyId, $input->targetDriveId);
        if ($targetDrive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404, detail: 'Target drive not found.');
        }
        $this->guard->assertCanWriteDrive($targetDrive, $ctx);

        $crossCompany = isset($targetDrive['company_id'], $sourceDrive['company_id'])
            && strtolower((string) $targetDrive['company_id']) !== strtolower((string) $sourceDrive['company_id']);
        $crossDrive = strtolower((string) $node['drive_id']) !== strtolower($input->targetDriveId);

        if ($crossCompany || $crossDrive) {
            if ($this->nodes->hasActiveLegalHold($ctx->accountId->value, $companyId, $input->nodeId)) {
                throw DocumentVaultProblems::legalHoldLocked('LegalHold blocks moving this node across drives or companies.');
            }
            if ($this->deletionGuard !== null) {
                $this->deletionGuard->assertCanDelete($ctx->accountId->value, $companyId, (string) $node['drive_id'], [$input->nodeId]);
            }
        }

        $moved = $this->nodes->moveNode(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            nodeId: $input->nodeId,
            targetDriveId: $input->targetDriveId,
            targetParentId: $input->targetParentId,
            newName: $input->newName,
        );

        return new MoveNodeOutput(
            nodeId: (string) ($moved['id'] ?? $moved['node_id'] ?? $input->nodeId),
            targetDriveId: $input->targetDriveId,
            targetParentId: $input->targetParentId,
            outboxEvent: 'files.node.moved.v1',
        );
    }
}

final readonly class MoveNodeInput
{
    public function __construct(
        public string $nodeId,
        public string $targetDriveId,
        public ?string $targetParentId = null,
        public ?string $newName = null,
        public ?string $confirmationToken = null,
    ) {}
}

final readonly class MoveNodeOutput
{
    public function __construct(
        public string $nodeId,
        public string $targetDriveId,
        public ?string $targetParentId,
        public string $outboxEvent,
    ) {}
}
