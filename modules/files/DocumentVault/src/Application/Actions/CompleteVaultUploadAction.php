<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CompleteVaultUploadInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\FilesExecutionScope;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\CompleteTusUploadAction;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Support\Str;

#[Operation(id: 'files.uploads.complete', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Complete and commit a staged vault upload')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/uploads/complete')]
#[RequiresPermission('files.node.create')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class CompleteVaultUploadAction
{
    public function __construct(
        private CompleteTusUploadAction $complete,
        private ?FilesExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(CompleteVaultUploadInput $in, OperationContext $ctx): DocumentVaultPayloadOutput
    {
        if (!Str::isUuid($in->uploadId)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'invalid_upload_id',
                detail: 'Invalid upload_id UUID.',
                retryable: false,
                httpStatusOverride: 422,
            );
        }

        $exec = $this->executionScope ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'files_scope_required',
            detail: 'Files request scope is required.',
            retryable: false,
            httpStatusOverride: 403,
        );
        $idempotencyKey = $ctx->idempotencyKey ?? $in->idempotencyKey ?? '';

        return new DocumentVaultPayloadOutput(
            $this->complete->execute(new FilesScope($exec->scope), $exec->actor, $in->uploadId, $idempotencyKey),
        );
    }
}
