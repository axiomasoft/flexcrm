<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\GetDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateActorGuard;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateCatalog;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'files.templates.show', mutation: false, summary: 'Get a document template by ID')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/templates/{id}')]
#[RequiresPermission('files.template.view')]
#[RequiresEntitlement(featureKey: 'files.templates.enabled')]
final readonly class GetDocumentTemplateQuery
{
    public function __construct(
        private TemplateCatalog $templates,
        private RenderEntitlements $entitlements,
        private TemplateActorGuard $actors,
        private ?ScopeContext $boundScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetDocumentTemplateInput $in, OperationContext $ctx): DocumentTemplatesPayloadOutput
    {
        $scope = OperationScopeResolver::resolve($this->boundScope, $ctx);
        $this->actors->assertForScope($scope);
        $this->entitlements->storageLimit($scope->accountId);

        return new DocumentTemplatesPayloadOutput($this->templates->find($scope, $in->id));
    }
}
