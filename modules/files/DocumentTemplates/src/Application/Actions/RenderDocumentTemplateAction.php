<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DocumentTemplatesPayloadOutput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\RenderDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Contracts\DocumentTemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderRequestDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers\DocumentTemplatesEndpointCatalog;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'files.templates.render', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Render a document template')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/templates/{id}/render', successStatus: 202)]
#[ExposeMcp(name: 'files_render_template', description: 'Render a document template into DOCX or PDF from a snapshot.')]
#[RequiresPermission('files.template.render')]
#[RequiresEntitlement(featureKey: 'files.templates.enabled')]
final readonly class RenderDocumentTemplateAction
{
    public function __construct(
        private DocumentTemplateCatalog $renders,
        private JcsCanonicalizer $jcs,
        private ?ScopeContext $boundScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] RenderDocumentTemplateInput $in, OperationContext $ctx): DocumentTemplatesPayloadOutput
    {
        $scope = $this->boundScope ?? DocumentTemplatesEndpointCatalog::scopeFromOperation($ctx);
        $key = $ctx->idempotencyKey ?? $in->idempotencyKey;
        if ($ctx->idempotencyKey !== null && $in->idempotencyKey !== null && $in->idempotencyKey !== $ctx->idempotencyKey) {
            throw DocumentTemplatesProblems::fromCode('invalid_render_request');
        }
        $body = (object) array_filter([
            'target_drive_id' => $in->targetDriveId,
            'target_folder_node_id' => $in->targetFolderNodeId,
            'output_format' => $in->outputFormat,
            'output_formats' => $in->outputFormats,
            'snapshot' => json_decode(json_encode($in->snapshot, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR),
            'data_snapshot_sha256' => $in->dataSnapshotSha256,
            'legal_hold_policy' => $in->legalHoldPolicy !== null ? (object) $in->legalHoldPolicy : null,
            'source_entity_type' => $in->sourceEntityType,
            'source_entity_id' => $in->sourceEntityId,
            'idempotency_key' => $key,
        ], static fn (mixed $v): bool => $v !== null);

        return new DocumentTemplatesPayloadOutput(
            $this->renders->render($scope, RenderRequestDto::fromObject($body, $this->jcs, $in->id))->fields(),
        );
    }
}
