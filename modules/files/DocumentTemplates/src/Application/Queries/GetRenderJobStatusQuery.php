<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\GetRenderJobStatusInput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Contracts\DocumentTemplateCatalog;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'files.templates.status', mutation: false, summary: 'Get document template render job status')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/templates/jobs/{job}')]
#[RequiresPermission('files.template.view')]
#[RequiresEntitlement(featureKey: 'files.templates.enabled')]
final readonly class GetRenderJobStatusQuery
{
    public function __construct(
        private DocumentTemplateCatalog $renders,
        private ?ScopeContext $boundScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetRenderJobStatusInput $in, OperationContext $ctx): DocumentTemplatesPayloadOutput
    {
        $scope = OperationScopeResolver::resolve($this->boundScope, $ctx);

        return new DocumentTemplatesPayloadOutput($this->renders->status($scope, $in->job)->fields());
    }
}
