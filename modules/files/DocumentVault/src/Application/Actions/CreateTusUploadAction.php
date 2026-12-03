<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CreateTusUploadInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\FilesExecutionScope;
use FlexCrm\Modules\DocumentVault\Contracts\TusUploadOptions;
use FlexCrm\Modules\DocumentVault\Contracts\TusUploadRepository;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'files.uploads.tus.create', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Create a resumable TUS 1.0.0 upload session')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/uploads/tus', successStatus: 201)]
#[RequiresPermission('files.node.create')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class CreateTusUploadAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private TusUploadRepository $sessions,
        private ?FilesExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateTusUploadInput $in, OperationContext $ctx): DocumentVaultPayloadOutput
    {
        $exec = $this->executionScope ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'files_scope_required',
            detail: 'Files request scope is required.',
            retryable: false,
            httpStatusOverride: 403,
        );

        $length = $in->uploadLength ?? $exec->uploadLength;
        if ($length === null) {
            throw new UploadRefusal('invalid_upload_header', 422);
        }
        if ($length < 0 || $length > 5_368_709_120) {
            throw new UploadRefusal('file_size_exceeded', 413);
        }
        if (
            preg_match(self::UUID_PATTERN, $in->driveId) !== 1
            || ($in->parentId !== null && preg_match(self::UUID_PATTERN, $in->parentId) !== 1)
            || ($in->nodeId !== null && preg_match(self::UUID_PATTERN, $in->nodeId) !== 1)
            || ($in->name !== null && mb_strlen($in->name) > 255)
            || ($in->mimeType !== null && mb_strlen($in->mimeType) > 191)
            || ($in->sha256 !== null && preg_match('/\A[a-f0-9]{64}\z/', $in->sha256) !== 1)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'validation_failed',
                detail: 'Invalid TUS upload session parameters.',
                retryable: false,
                httpStatusOverride: 422,
            );
        }

        $upload = $this->sessions->start(
            new FilesScope($exec->scope),
            $exec->actor,
            $in->driveId,
            new TusUploadOptions(
                length: $length,
                parent: $in->parentId,
                node: $in->nodeId,
                name: $in->name,
                mime: $in->mimeType,
                sha256: $in->sha256,
            ),
        );

        return new DocumentVaultPayloadOutput([
            'upload_id' => $upload,
            'location' => '/api/v1/files/uploads/tus/'.$upload,
            'upload_offset' => '0',
        ]);
    }
}
