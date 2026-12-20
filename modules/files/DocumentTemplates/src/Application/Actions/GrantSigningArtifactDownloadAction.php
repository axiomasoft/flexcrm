<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SealRenderedRevisionRepository;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Wire\WorkflowsSigningSafeAccessClient;
use FlexCrm\Modules\DocumentVault\Application\Stream\Services\StreamGrant;
use FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

#[Operation(
    id: 'files.signing.safe.download',
    mutation: false,
    transactional: false,
    summary: 'Issue a short-lived signing-bound stream grant after intersecting Workflows and Files download rights',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/signing/safe/{artifact}/download-grant', successStatus: 200)]
#[RequiresPermission('files.signing.safe.download')]
#[RequiresEntitlement(featureKey: 'files.templates.enabled')]
final readonly class GrantSigningArtifactDownloadAction
{
    public const int DEFAULT_TTL_SECONDS = 60;

    public function __construct(
        private SealRenderedRevisionRepository $seals,
        private WorkflowsSigningSafeAccessClient $safeAccess,
        private DownloadRepository $downloads,
        private StreamGrant $grants,
        private RenderEntitlements $entitlements,
        private AuthFactory $auth,
        private ?ScopeContext $boundScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DownloadSigningArtifactInput $in, OperationContext $ctx): DocumentTemplatesPayloadOutput
    {
        $scope = OperationScopeResolver::resolve($this->boundScope, $ctx);
        $actor = OperationScopeResolver::requirePermission($this->auth, $scope, 'files.signing.safe.download');
        $this->entitlements->storageLimit($scope->accountId, OperationScopeResolver::policyEpoch($scope, $ctx));
        $artifact = $this->seals->findSafeArtifact($scope, $in->artifact, $actor);
        if ($artifact === null) {
            throw DocumentTemplatesProblems::fromCode('signing_artifact_not_found', 404);
        }
        if (strtolower($artifact['revisionRef']) !== strtolower($in->revisionRef)) {
            throw DocumentTemplatesProblems::fromCode('signing_revision_mismatch', 422);
        }

        $envelopeRef = strtolower($in->envelopeRef);

        // Cross-cell authorization must happen outside any Files DB transaction.
        $decisions = $this->safeAccess->checkBatch($scope, 'download', [[
            'checkRef' => $artifact['artifactId'],
            'sourceRef' => [
                'nodeId' => $artifact['nodeId'],
                'revisionKind' => $artifact['revisionKind'],
                'revisionId' => $artifact['revisionRef'],
            ],
            'sourceDigest' => $artifact['sourceDigest'],
            'envelopeRef' => $envelopeRef,
        ]]);
        if (($decisions[$artifact['artifactId']] ?? false) !== true) {
            throw DocumentTemplatesProblems::fromCode('signing_download_denied', 403);
        }

        $vaultScope = new FilesScope($scope);
        $selected = $this->downloads->authorize($vaultScope, $actor, $artifact['nodeId'], $artifact['revisionRef']);
        $grant = $this->grants->issueSigning(
            scope: $vaultScope,
            node: $artifact['nodeId'],
            revision: $selected['revision'],
            revisionKind: $artifact['revisionKind'],
            sourceDigest: $artifact['sourceDigest'],
            envelopeRef: $envelopeRef,
            ttl: self::DEFAULT_TTL_SECONDS,
            now: time(),
        );

        // Do not log the issued downloadPath.
        return new DocumentTemplatesPayloadOutput([
            'downloadPath' => '/api/v1/files/stream/'.rawurlencode($grant),
            'method' => 'GET',
            'expiresIn' => self::DEFAULT_TTL_SECONDS,
        ]);
    }
}

final readonly class DownloadSigningArtifactInput
{
    public function __construct(
        #[FromRoute] public string $artifact,
        public string $revisionRef,
        public string $envelopeRef,
    ) {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $artifact) !== 1
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $revisionRef) !== 1
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $envelopeRef) !== 1) {
            throw DocumentTemplatesProblems::fromCode('invalid_download_grant_request', 422);
        }
    }
}
