<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use Flex\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\GetDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateActorGuard;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateCatalog;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
