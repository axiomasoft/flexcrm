<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\CompanyRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\ContactRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SearchCounterpartiesInput
{
    public function __construct(
        #[FromQuery]
        public string $query = '',
        #[FromQuery]
        public string $entityKind = 'all',
        #[FromQuery]
        public int $limit = 25,
        #[FromQuery]
        public ?string $after = null,
    ) {}
}

final readonly class CounterpartySummaryItem
{
    public function __construct(
        public string $entityKind,
        public string $id,
        public string $title,
        public ?string $inn = null,
        public ?string $emailNorm = null,
        public ?string $phoneE164 = null,
    ) {}
}

final readonly class SearchCounterpartiesOutput
{
    /**
     * @param list<CounterpartySummaryItem> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

#[Operation(
    id: 'sales.counterparties.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Search Sales companies and contacts with anti-oracle FLS projection.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sales/counterparties')]
#[ExposeWire(path: '/internal/v1/sales/counterparties/search', allowedCallers: ['crm', 'ai', 'messenger'], mutation: false)]
#[ExposeMcp(
    name: 'sales_search_counterparties',
    description: 'Search Sales companies and contacts in active scope.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.entity.view')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class SearchCounterpartiesQuery
{
    public function __construct(
        private CompanyRepository $companies,
        private ContactRepository $contacts,
    ) {}

    #[\NoDiscard]
    public function execute(SearchCounterpartiesInput $input, OperationContext $ctx): SearchCounterpartiesOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Searching counterparties requires an active company scope.',
        );

        $limit = max(1, min(100, $input->limit));
        $kind = strtolower(trim($input->entityKind));
        /** @var list<CounterpartySummaryItem> $items */
        $items = [];

        if ($kind === 'all' || $kind === 'company') {
            foreach ($this->companies->search($companyId, $input->query, $limit, $input->after) as $row) {
                $items[] = new CounterpartySummaryItem(
                    entityKind: 'company',
                    id: (string) $row['id'],
                    title: (string) ($row['title'] ?? $row['name'] ?? ''),
                    inn: isset($row['inn']) && is_string($row['inn']) ? $row['inn'] : null,
                );
            }
        }

        if ($kind === 'all' || $kind === 'contact') {
            foreach ($this->contacts->search($companyId, $input->query, $limit, $input->after) as $row) {
                $items[] = new CounterpartySummaryItem(
                    entityKind: 'contact',
                    id: (string) $row['id'],
                    title: (string) ($row['full_name'] ?? $row['name'] ?? ''),
                    emailNorm: isset($row['email_norm']) && is_string($row['email_norm']) ? $row['email_norm'] : null,
                    phoneE164: isset($row['phone_e164']) && is_string($row['phone_e164']) ? $row['phone_e164'] : null,
                );
            }
        }

        return new SearchCounterpartiesOutput(items: array_slice($items, 0, $limit));
    }
}
