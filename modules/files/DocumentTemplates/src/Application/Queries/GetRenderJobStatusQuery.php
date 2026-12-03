<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\GetRenderJobStatusInput;
use FlexCrm\Modules\DocumentTemplates\Contracts\DocumentTemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers\DocumentTemplatesEndpointCatalog;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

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
        $scope = $this->boundScope ?? DocumentTemplatesEndpointCatalog::scopeFromOperation($ctx);

        return new DocumentTemplatesPayloadOutput($this->renders->status($scope, $in->job)->fields());
    }
}
