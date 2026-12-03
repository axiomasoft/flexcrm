<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldDefinitionRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\SmartProcessType;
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
    id: 'smart_process.types.describe',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Describe a smart-process type with its pipelines, stages, custom fields, and quota usage.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/smart-processes/types/{typeSlug}')]
#[ExposeWire(path: '/internal/v1/smart-process/types/describe', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'sp_describe_type',
    description: 'Describe a smart-process type sp.<slug> including pipelines, stages, fields, and index/unique quotas.',
    readOnlyHint: true,
)]
#[RequiresPermission('smart_process.type.view')]
#[RequiresEntitlement(featureKey: 'smart_process.core.enabled', appSlot: 'plan:base')]
final readonly class DescribeSmartProcessTypeQuery
{
    public function __construct(
        private SmartProcessTypeRepository $types,
        private CustomFieldDefinitionRepository $definitions,
    ) {}

    #[\NoDiscard]
    public function execute(DescribeSmartProcessTypeInput $input, OperationContext $ctx): DescribeSmartProcessTypeOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Describing a smart-process type requires an active company.',
        );

        $typeRow = $this->types->findBySlug($companyId, $input->typeSlug);
        if ($typeRow === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'smart_process.type_not_found',
                detail: sprintf('Smart process type "%s" was not found.', $input->typeSlug),
            );
        }
        $type = SmartProcessType::fromRow($typeRow);

        $pipelines = [];
        foreach ($this->types->listPipelines($companyId, $type->id) as $p) {
            $pipelines[] = [
                'id' => $p['id'],
                'title' => $p['title'],
                'is_default' => $p['is_default'],
                'sort_order' => $p['sort_order'],
            ];
        }

        $stages = [];
        foreach ($this->types->listStages($companyId, $type->id) as $s) {
            $stages[] = [
                'id' => $s['id'],
                'pipeline_id' => $s['pipeline_id'],
                'code' => $s['code'],
                'title' => $s['title'],
                'sort_order' => $s['sort_order'],
                'is_terminal' => $s['is_terminal'],
            ];
        }

        $fields = [];
        $indexedUsed = 0;
        $uniqueUsed = 0;
        foreach ($this->definitions->listByEntityType($companyId, $type->entityTypeKey) as $f) {
            if ($f['is_indexed']) {
                ++$indexedUsed;
            }
            if ($f['is_unique']) {
                ++$uniqueUsed;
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
            ];
        }

        return new DescribeSmartProcessTypeOutput(
            processTypeId: $type->id,
            slug: $type->slug,
            entityTypeKey: $type->entityTypeKey,
            title: $type->title,
            schemaVersion: $type->schemaVersion,
            pipelines: $pipelines,
            stages: $stages,
            fields: $fields,
            indexedFieldsUsed: $indexedUsed,
            uniqueFieldsUsed: $uniqueUsed,
        );
    }
}
