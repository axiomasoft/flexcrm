<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\SmartProcessTypeRepository;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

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
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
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
