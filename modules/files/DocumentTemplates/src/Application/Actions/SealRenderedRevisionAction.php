<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\SealRenderedRevisionInput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SealRenderedRevisionRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

#[Operation(
    id: 'files.templates.seal_rendered_revision',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Seal a completed rendered revision with verified SHA-256 digest and retention hold',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/templates/jobs/{job}/seal', successStatus: 201)]
#[RequiresPermission('files.template.seal')]
#[RequiresEntitlement(featureKey: 'files.templates.enabled')]
final readonly class SealRenderedRevisionAction
{
    public function __construct(
        private SealRenderedRevisionRepository $seals,
        private RenderEntitlements $entitlements,
        private AuthFactory $auth,
        private ?ScopeContext $boundScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] SealRenderedRevisionInput $in, OperationContext $ctx): DocumentTemplatesPayloadOutput
    {
        $scope = OperationScopeResolver::resolve($this->boundScope, $ctx);
        OperationScopeResolver::requirePermission($this->auth, $scope, 'files.template.seal');
        $this->entitlements->storageLimit($scope->accountId, OperationScopeResolver::policyEpoch($scope, $ctx));
        if ($ctx->idempotencyKey === null || $ctx->idempotencyKey === '') {
            throw DocumentTemplatesProblems::fromCode('idempotency_key_required', 400);
        }

        return new DocumentTemplatesPayloadOutput(
            $this->seals->seal($scope, $in, $ctx->idempotencyKey),
        );
    }
}
