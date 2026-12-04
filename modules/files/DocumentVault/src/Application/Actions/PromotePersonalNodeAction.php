<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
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
 * Promotes a file node from `PersonalDrive` to a `ProjectDrive` or `EntityDrive` without copying the S3 blob
 * (`files.nodes.promote_from_personal_drive`, MCP `files_promote_from_personal_drive`).
 *
 * Enforces `ConditionalOnTaint` HITL ConfirmationGate whenever `$input->tainted` is true.
 */
#[Operation(
    id: 'files.nodes.promote_from_personal_drive',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Promote a node from PersonalDrive to ProjectDrive or EntityDrive without copying S3 blobs (ConditionalOnTaint).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/nodes/{nodeId}/promote')]
#[ExposeWire(
    path: '/internal/v1/files/nodes/promote-from-personal-drive',
    allowedCallers: ['crm', 'files', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'files_promote_from_personal_drive',
    description: 'Promote a file node from PersonalDrive into a ProjectDrive or EntityDrive without copying blobs.',
    idempotentHint: true,
)]
#[RequiresPermission('files.node.create')]
#[RequiresEntitlement(featureKey: 'files.core.enabled', appSlot: 'plan:base')]
final readonly class PromotePersonalNodeAction
{
    public const string OPERATION_ID = 'files.nodes.promote_from_personal_drive';
    public const string HITL_POLICY_MODE = 'conditional_on_taint';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param ?Closure(OperationContext, string, string, string): bool $confirmationVerifier
     */
    public function __construct(
        private NodeRepository $nodes,
        private DriveRepository $drives,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
        private ?Closure $confirmationVerifier = null,
        private ?string $confirmationSecret = null,
    ) {}

    #[\NoDiscard]
    public function execute(PromotePersonalNodeInput $input, OperationContext $ctx): PromotePersonalNodeOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->nodeId) !== 1
            || preg_match(self::UUID_PATTERN, $input->targetDriveId) !== 1
            || ($input->targetParentId !== null && preg_match(self::UUID_PATTERN, $input->targetParentId) !== 1)) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid nodeId and targetDriveId UUIDs are required.');
        }

        if ($input->tainted) {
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
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $source = $this->nodes->findById($ctx->accountId->value, $companyId, $input->nodeId);
        if ($source === null) {
            throw DocumentVaultProblems::fromCode('node_not_found', 404, detail: 'PersonalDrive node was not found.');
        }

        $sourceDrive = $this->drives->findById($ctx->accountId->value, $companyId, (string) $source['drive_id']);
        if ($sourceDrive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404);
        }

        $sourceProfile = $this->guard->resolveProfile((string) ($sourceDrive['drive_profile'] ?? $sourceDrive['profile'] ?? ''));
        if ($sourceProfile->profileCode !== FlexCrmDrivePermissionGuard::PROFILE_PERSONAL) {
            throw DocumentVaultProblems::fromCode(
                'validation_failed',
                422,
                detail: 'promote_from_personal_drive requires a source node inside PersonalDrive.',
            );
        }
        $this->guard->assertPersonalDriveIsolation($sourceDrive, $ctx);
        $this->guard->assertCanReadNode($source, $ctx, $sourceDrive, 'view');

        $targetDrive = $this->drives->findById($ctx->accountId->value, $companyId, $input->targetDriveId);
        if ($targetDrive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404, detail: 'Target drive not found.');
        }
        $targetProfile = $this->guard->resolveProfile((string) ($targetDrive['drive_profile'] ?? $targetDrive['profile'] ?? ''));
        if (! in_array($targetProfile->profileCode, [
            FlexCrmDrivePermissionGuard::PROFILE_PROJECT,
            FlexCrmDrivePermissionGuard::PROFILE_ENTITY,
        ], true)) {
            throw DocumentVaultProblems::fromCode(
                'validation_failed',
                422,
                detail: 'Target drive for promotion must be ProjectDrive or EntityDrive.',
            );
        }
        $this->guard->assertCanWriteDrive($targetDrive, $ctx);

        $moved = $this->nodes->moveNode(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            nodeId: $input->nodeId,
            targetDriveId: $input->targetDriveId,
            targetParentId: $input->targetParentId,
            newName: $input->newName,
        );

        return new PromotePersonalNodeOutput(
            nodeId: (string) ($moved['id'] ?? $moved['node_id'] ?? $input->nodeId),
            targetDriveId: $input->targetDriveId,
            targetProfile: $targetProfile->profileCode,
            blobId: (string) ($moved['blob_id'] ?? $source['blob_id'] ?? ''),
            s3CopiesPerformed: 0,
            outboxEvent: 'files.node.moved.v1',
        );
    }
}

final readonly class PromotePersonalNodeInput
{
    public function __construct(
        public string $nodeId,
        public string $targetDriveId,
        public ?string $targetParentId = null,
        public ?string $newName = null,
        public bool $tainted = false,
        public ?string $confirmationToken = null,
    ) {}
}

final readonly class PromotePersonalNodeOutput
{
    public function __construct(
        public string $nodeId,
        public string $targetDriveId,
        public string $targetProfile,
        public string $blobId,
        public int $s3CopiesPerformed,
        public string $outboxEvent,
    ) {}
}
