<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\FilesExecutionScope;
use FlexCrm\Modules\DocumentVault\Application\Dtos\IssueDownloadGrantInput;
use FlexCrm\Modules\DocumentVault\Application\Stream\Services\StreamGrant;
use FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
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
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] #[FromQuery] IssueDownloadGrantInput $in, OperationContext $ctx): DocumentVaultPayloadOutput
    {
        $ttl = filter_var($in->ttl, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
        if ($ttl === false) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'invalid_stream_grant_ttl',
                detail: 'Stream grant TTL must be an integer between 1 and 300.',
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
        $vaultScope = new FilesScope($exec->scope);
        $selected = $this->downloads->authorize($vaultScope, $exec->actor, $in->node, null);
        $grant = $this->grants->issue($vaultScope, $in->node, $selected['revision'], $ttl, time());

        return new DocumentVaultPayloadOutput(['stream_grant' => $grant]);
    }
}
