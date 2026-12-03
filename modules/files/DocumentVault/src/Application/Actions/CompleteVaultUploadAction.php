<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexCrm\Modules\DocumentVault\Application\Dtos\CompleteVaultUploadInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\FilesExecutionScope;
use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\CompleteTusUploadAction;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScopeFactory;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'files.uploads.complete', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Complete and commit a staged vault upload')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/uploads/complete')]
#[RequiresPermission('files.node.create')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class CompleteVaultUploadAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private CompleteTusUploadAction $complete,
        private ?FilesExecutionScope $executionScope = null,
        private ?VaultScopeFactory $scopes = null,
    ) {}

    #[\NoDiscard]
    public function execute(CompleteVaultUploadInput $in, OperationContext $ctx): DocumentVaultPayloadOutput
    {
        if (preg_match(self::UUID_PATTERN, $in->uploadId) !== 1) {
            throw DocumentVaultProblems::fromCode('invalid_upload_id', 422, detail: 'Invalid upload_id UUID.');
        }

        $exec = $this->executionScope ?? throw DocumentVaultProblems::fromCode(
            'files_scope_required',
            403,
            detail: 'Files request scope is required.',
        );
        $vaultScope = $exec->vaultScope ?? ($this->scopes?->forContext($exec->scope)
            ?? throw DocumentVaultProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.'));
        $idempotencyKey = $ctx->idempotencyKey ?? $in->idempotencyKey ?? '';

        return new DocumentVaultPayloadOutput(
            $this->complete->execute($vaultScope, $exec->actor, $in->uploadId, $idempotencyKey),
        );
    }
}
