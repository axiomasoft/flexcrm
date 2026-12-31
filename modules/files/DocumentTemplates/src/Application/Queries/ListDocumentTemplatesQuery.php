<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\ListDocumentTemplatesInput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderRequestDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateActorGuard;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateCatalog;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromQuery;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'files.templates.index', mutation: false, summary: 'List document templates')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/templates')]
#[RequiresPermission('files.template.view')]
#[RequiresEntitlement(featureKey: 'files.templates.enabled')]
final readonly class ListDocumentTemplatesQuery
{
    public function __construct(
        private TemplateCatalog $templates,
        private RenderEntitlements $entitlements,
        private TemplateActorGuard $actors,
        private ?ScopeContext $boundScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromQuery] ListDocumentTemplatesInput $in, OperationContext $ctx): DocumentTemplatesPayloadOutput
    {
        $scope = OperationScopeResolver::resolve($this->boundScope, $ctx);
        $this->actors->assertForScope($scope);
        $this->entitlements->storageLimit($scope->accountId);

        return new DocumentTemplatesPayloadOutput([
            'data' => $this->templates->list($scope, $in->after === null ? null : RenderRequestDto::uuid($in->after)),
        ]);
    }
}
