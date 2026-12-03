<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\FilesExecutionScope;
use FlexCrm\Modules\DocumentVault\Application\Dtos\IssueDownloadGrantInput;
use FlexCrm\Modules\DocumentVault\Application\Stream\Services\StreamGrant;
use FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScopeFactory;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'files.download.issue_grant', mutation: false, summary: 'Issue a short-lived download stream grant for a file node')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/files/{node}/stream')]
#[RequiresPermission('files.node.read')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class IssueDownloadGrantAction
{
    public function __construct(
        private StreamGrant $grants,
        private DownloadRepository $downloads,
        private ?FilesExecutionScope $executionScope = null,
        private ?VaultScopeFactory $scopes = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] #[FromQuery] IssueDownloadGrantInput $in, OperationContext $ctx): DocumentVaultPayloadOutput
    {
        $ttl = filter_var($in->ttl, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
        if ($ttl === false) {
            throw DocumentVaultProblems::fromCode(
                'invalid_stream_grant_ttl',
                422,
                detail: 'Stream grant TTL must be an integer between 1 and 300.',
            );
        }

        $exec = $this->executionScope ?? throw DocumentVaultProblems::fromCode(
            'files_scope_required',
            403,
            detail: 'Files request scope is required.',
        );
        $vaultScope = $exec->vaultScope ?? ($this->scopes?->forContext($exec->scope)
            ?? throw DocumentVaultProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.'));
        $selected = $this->downloads->authorize($vaultScope, $exec->actor, $in->node, null);
        $grant = $this->grants->issue($vaultScope, $in->node, $selected['revision'], $ttl, time());

        return new DocumentVaultPayloadOutput(['stream_grant' => $grant]);
    }
}
