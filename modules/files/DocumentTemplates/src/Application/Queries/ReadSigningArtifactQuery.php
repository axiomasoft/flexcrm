<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SealRenderedRevisionRepository;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Wire\WorkflowsSigningSafeAccessClient;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

#[Operation(
    id: 'files.signing.safe.read',
    mutation: false,
    transactional: false,
    summary: 'Read signing safe artifact metadata with live Workflows authorization and digest gated by verify',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/files/signing/safe/{artifact}', successStatus: 200)]
#[RequiresPermission('files.signing.safe.view')]
#[RequiresEntitlement(featureKey: 'files.templates.enabled')]
final readonly class ReadSigningArtifactQuery
{
    public function __construct(
        private SealRenderedRevisionRepository $seals,
        private WorkflowsSigningSafeAccessClient $safeAccess,
        private RenderEntitlements $entitlements,
        private AuthFactory $auth,
        private ?ScopeContext $boundScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] ReadSigningArtifactInput $in, OperationContext $ctx): DocumentTemplatesPayloadOutput
    {
        $scope = OperationScopeResolver::resolve($this->boundScope, $ctx);
        $actor = OperationScopeResolver::requirePermission($this->auth, $scope, 'files.signing.safe.view');
        $this->entitlements->storageLimit($scope->accountId, OperationScopeResolver::policyEpoch($scope, $ctx));
        $artifact = $this->seals->findSafeArtifact($scope, $in->artifact, $actor);
        if ($artifact === null) {
            throw DocumentTemplatesProblems::fromCode('signing_artifact_not_found', 404);
        }

        $check = [
            'checkRef' => $artifact['artifactId'],
            'sourceRef' => [
                'nodeId' => $artifact['nodeId'],
                'revisionKind' => $artifact['revisionKind'],
                'revisionId' => $artifact['revisionRef'],
            ],
            'sourceDigest' => $artifact['sourceDigest'],
        ];

        $readDecisions = $this->safeAccess->checkBatch($scope, 'read', [$check]);
        if (($readDecisions[$artifact['artifactId']] ?? false) !== true) {
            throw DocumentTemplatesProblems::fromCode('signing_artifact_not_found', 404);
        }

        $verifyDecisions = $this->safeAccess->checkBatch($scope, 'verify', [$check]);
        $canVerify = ($verifyDecisions[$artifact['artifactId']] ?? false) === true;

        $downloadDecisions = $this->safeAccess->checkBatch($scope, 'download', [$check]);
        $canDownload = ($downloadDecisions[$artifact['artifactId']] ?? false) === true;

        $capabilities = ['read'];
        if ($canVerify) {
            $capabilities[] = 'verify';
        }
        if ($canDownload) {
            $capabilities[] = 'download';
        }

        $payload = [
            'artifactId' => $artifact['artifactId'],
            'nodeId' => $artifact['nodeId'],
            'revisionKind' => $artifact['revisionKind'],
            'revisionRef' => $artifact['revisionRef'],
            'state' => $artifact['state'],
            'hold' => $artifact['hold'],
            'capabilities' => $capabilities,
            'issuedAt' => $artifact['issuedAt'],
        ];
        if ($canVerify) {
            $payload['artifactDigest'] = $artifact['sourceDigest'];
        }

        return new DocumentTemplatesPayloadOutput($payload);
    }
}
