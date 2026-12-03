<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\UpdateDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Application\Template\Actions\SaveDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateActorGuard;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateDefinition;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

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
