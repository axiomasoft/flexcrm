<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CardLayoutRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldDefinitionRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\CustomFieldDefinition;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'constructors.schema.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Inspect custom field definitions, index/unique quota consumption, and CardLayouts for an entity type.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/constructors/entities/{entityTypeKey}/schema')]
#[ExposeWire(path: '/internal/v1/constructors/schemas/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'constructors_list_entity_schema',
    description: 'List custom fields, quota usage (15 indexed / 5 unique), and card layouts for an entity type.',
    readOnlyHint: true,
)]
#[RequiresPermission('smart_process.type.view')]
#[RequiresEntitlement(featureKey: 'smart_process.core.enabled', appSlot: 'plan:base')]
final readonly class ListEntitySchemaQuery
{
    public function __construct(
        private CustomFieldDefinitionRepository $definitions,
        private CardLayoutRepository $layouts,
    ) {}

    #[\NoDiscard]
    public function execute(ListEntitySchemaInput $input, OperationContext $ctx): ListEntitySchemaOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Listing entity schema requires an active company.',
        );

        if (preg_match(CustomFieldDefinition::ENTITY_TYPE_PATTERN, $input->entityTypeKey) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_entity_type_key',
                detail: sprintf('Entity type key "%s" is malformed.', $input->entityTypeKey),
            );
        }

        $fields = [];
        $indexedCount = 0;
        $uniqueCount = 0;
        foreach ($this->definitions->listByEntityType($companyId, $input->entityTypeKey) as $f) {
            if ($f['is_indexed']) {
                ++$indexedCount;
            }
            if ($f['is_unique']) {
                ++$uniqueCount;
            }
            $fields[] = [
                'id' => $f['id'],
                'field_uid' => $f['field_uid'],
                'field_slug' => $f['field_slug'],
                'field_type' => $f['field_type'],
                'decimal_scale' => $f['decimal_scale'],
                'dictionary_id' => $f['dictionary_id'],
                'is_indexed' => $f['is_indexed'],
                'is_unique' => $f['is_unique'],
                'is_required' => $f['is_required'],
                'options_count' => count($f['options']),
            ];
        }

        $cardLayouts = [];
        foreach ($this->layouts->listForEntityType($companyId, $input->entityTypeKey) as $l) {
            $cardLayouts[] = [
                'id' => $l['id'],
                'entity_type' => $l['entity_type'],
                'pipeline_id' => $l['pipeline_id'],
                'target_role_id' => $l['active_role_id'],
                'tabs_count' => count($l['tabs_schema']),
                'kanban_preview_count' => count($l['kanban_preview_fields']),
                'quick_create_count' => count($l['quick_create_fields']),
                'guest_safe_count' => count($l['guest_safe_fields']),
            ];
        }

        return new ListEntitySchemaOutput(
            entityTypeKey: $input->entityTypeKey,
            fields: $fields,
            cardLayouts: $cardLayouts,
            indexedFieldsUsed: $indexedCount,
            maxIndexedFields: CustomFieldDefinition::MAX_INDEXED_FIELDS,
            uniqueFieldsUsed: $uniqueCount,
            maxUniqueFields: CustomFieldDefinition::MAX_UNIQUE_FIELDS,
        );
    }
}
