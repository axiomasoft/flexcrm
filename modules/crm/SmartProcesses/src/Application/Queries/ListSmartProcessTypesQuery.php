<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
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
    id: 'smart_process.types.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'List registered dynamic smart-process types for the active company.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/smart-processes/types')]
#[ExposeWire(path: '/internal/v1/smart-process/types/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'sp_list_types',
    description: 'List dynamic smart-process types sp.<slug> registered in the active company.',
    readOnlyHint: true,
)]
#[RequiresPermission('smart_process.type.view')]
#[RequiresEntitlement(featureKey: 'smart_process.core.enabled', appSlot: 'plan:base')]
final readonly class ListSmartProcessTypesQuery
{
    public function __construct(
        private SmartProcessTypeRepository $types,
    ) {}

    #[\NoDiscard]
    public function execute(ListSmartProcessTypesInput $input, OperationContext $ctx): ListSmartProcessTypesOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Listing smart-process types requires an active company.',
        );

        $limit = max(1, min(50, $input->limit));
        $rows = $this->types->listByCompany($companyId);
        $total = count($rows);
        $sliced = array_slice($rows, 0, $limit);

        $items = [];
        foreach ($sliced as $row) {
            $items[] = [
                'id' => $row['id'],
                'slug' => $row['slug'],
                'entity_type_key' => $row['entity_type_key'],
                'title' => $row['title'],
                'schema_version' => $row['schema_version'],
            ];
        }

        return new ListSmartProcessTypesOutput(
            items: $items,
            total: $total,
        );
    }
}
