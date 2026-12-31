<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\UpdateDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Application\Template\Actions\SaveDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateActorGuard;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateDefinition;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'files.templates.update', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Update a document template')]
#[ExposeRest(method: HttpMethod::PUT, path: '/api/v1/templates/{id}')]
#[RequiresPermission('files.template.manage')]
#[RequiresEntitlement(featureKey: 'files.templates.enabled')]
final readonly class UpdateDocumentTemplateAction
{
    public function __construct(
        private SaveDocumentTemplateAction $save,
        private RenderEntitlements $entitlements,
        private TemplateActorGuard $actors,
        private ?ScopeContext $boundScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] UpdateDocumentTemplateInput $in, OperationContext $ctx): DocumentTemplatesPayloadOutput
    {
        $scope = OperationScopeResolver::resolve($this->boundScope, $ctx);
        $this->actors->assertForScope($scope);
        $this->entitlements->storageLimit($scope->accountId);

        $definition = TemplateDefinition::fromObject((object) [
            'code' => $in->code,
            'title' => $in->title,
            'engine' => $in->engine,
            'entity_scope' => $in->entityScope,
            'source_node_id' => $in->sourceNodeId,
            'source_revision_id' => $in->sourceRevisionId,
            'schema_variables' => $in->schemaVariables,
        ]);

        return new DocumentTemplatesPayloadOutput($this->save->execute($scope, $in->id, $definition));
    }
}
