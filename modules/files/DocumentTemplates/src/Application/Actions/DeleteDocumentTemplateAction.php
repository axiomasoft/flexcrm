<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DeleteDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateActorGuard;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateCatalog;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'files.templates.delete', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Deactivate a document template')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/templates/{id}', successStatus: 204)]
#[RequiresPermission('files.template.manage')]
#[RequiresEntitlement(featureKey: 'files.templates.enabled')]
final readonly class DeleteDocumentTemplateAction
{
    public function __construct(
        private TemplateCatalog $templates,
        private RenderEntitlements $entitlements,
        private TemplateActorGuard $actors,
        private ?ScopeContext $boundScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DeleteDocumentTemplateInput $in, OperationContext $ctx): DocumentTemplatesPayloadOutput
    {
        $scope = OperationScopeResolver::resolve($this->boundScope, $ctx);
        $this->actors->assertForScope($scope);
        $this->entitlements->storageLimit($scope->accountId);
        $this->templates->deactivate($scope, $in->id);

        return new DocumentTemplatesPayloadOutput();
    }
}
