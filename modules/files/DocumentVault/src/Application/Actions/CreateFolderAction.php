<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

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
 * Creates a folder inside an authorized DocumentVault drive (`files.folders.create`, MCP `files_create_folder`).
 */
#[Operation(
    id: 'files.folders.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Create a folder inside an authorized DocumentVault drive.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/folders', successStatus: 201)]
#[ExposeWire(
    path: '/internal/v1/files/folders/create',
    allowedCallers: ['files', 'crm', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'files_create_folder',
    description: 'Create a folder in an authorized destination following human confirmation.',
    idempotentHint: true,
)]
#[RequiresPermission('files.node.create')]
#[RequiresEntitlement(featureKey: 'files.core.enabled', appSlot: 'plan:base')]
final readonly class CreateFolderAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private NodeRepository $nodes,
        private DriveRepository $drives,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
    ) {}

    #[\NoDiscard]
    public function execute(CreateFolderInput $input, OperationContext $ctx): CreateFolderOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->driveId) !== 1
            || ($input->parentId !== null && preg_match(self::UUID_PATTERN, $input->parentId) !== 1)) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid driveId and parentId UUIDs are required.');
        }

        $name = trim($input->name);
        if ($name === '' || iconv_strlen($name, 'UTF-8') > 255 || str_contains($name, '/') || str_contains($name, '\\')) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Folder name must be 1..255 characters without path separators.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $drive = $this->drives->findById($ctx->accountId->value, $companyId, $input->driveId);
        if ($drive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404);
        }
        $this->guard->assertCanWriteDrive($drive, $ctx);

        if ($input->parentId !== null) {
            $parent = $this->nodes->findById($ctx->accountId->value, $companyId, $input->parentId);
            if ($parent === null || ($parent['kind'] ?? 'folder') !== 'folder') {
                throw DocumentVaultProblems::fromCode('parent_not_found', 404, detail: 'Parent folder not found.');
            }
            $this->guard->assertCanReadNode($parent, $ctx, $drive, 'view');
        }

        $created = $this->nodes->createFolder(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            driveId: $input->driveId,
            parentId: $input->parentId,
            name: $name,
            createdByUserId: $ctx->actorUserId->value,
        );

        return new CreateFolderOutput(
            nodeId: (string) ($created['id'] ?? $created['node_id']),
            driveId: $input->driveId,
            parentId: $input->parentId,
            name: $name,
            outboxEvent: 'files.node.created.v1',
        );
    }
}

final readonly class CreateFolderInput
{
    public function __construct(
        public string $driveId,
        public string $name,
        public ?string $parentId = null,
    ) {}
}

final readonly class CreateFolderOutput
{
    public function __construct(
        public string $nodeId,
        public string $driveId,
        public ?string $parentId,
        public string $name,
        public string $outboxEvent,
    ) {}
}
