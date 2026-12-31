<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use Flex\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\ListDocumentTemplatesInput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderRequestDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateActorGuard;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateCatalog;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromQuery;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
