<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzCatalogGateway;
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

final readonly class SearchCommerceCatalogInput
{
    public function __construct(
        #[FromQuery]
        public string $query = '',
        #[FromQuery]
        public ?string $categoryCode = null,
        #[FromQuery]
        public int $limit = 20,
        #[FromQuery]
        public ?string $after = null,
    ) {}
}

final readonly class CatalogVariantOutput
{
    public function __construct(
        public string $productId,
        public string $variantId,
        public string $sku,
        public string $title,
        public string $currency,
        public int $unitMinor,
        public string $status,
    ) {}
}

final readonly class SearchCommerceCatalogOutput
{
    /**
     * @param  list<CatalogVariantOutput>  $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor = null,
    ) {}
}

#[Operation(
    id: 'commerce.catalog.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 3000,
    summary: 'Search Commerce catalog products and sellable variants via CommerzCatalogGateway.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/commerce/catalog')]
#[ExposeWire(path: '/internal/v1/commerce/catalog/search', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'commerce_search_catalog',
    description: 'Search B2B Commerce catalog products and sellable variants.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'commerce.catalog.view')]
#[RequiresEntitlement(featureKey: 'commerce.core.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class SearchCommerceCatalogQuery
{
    public function __construct(
        private CommerzCatalogGateway $catalog,
    ) {}

    #[\NoDiscard]
    public function execute(SearchCommerceCatalogInput $input, OperationContext $ctx): SearchCommerceCatalogOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Searching commerce catalog requires an active company scope.',
        );

        $result = $this->catalog->searchProducts(
            companyId: $companyId,
            query: $input->query,
            categoryCode: $input->categoryCode,
            limit: max(1, min(100, $input->limit)),
            after: $input->after,
        );

        $items = [];
        foreach ($result['items'] as $item) {
            $items[] = new CatalogVariantOutput(
                productId: $item['product_id'],
                variantId: $item['variant_id'],
                sku: $item['sku'],
                title: $item['title'],
                currency: $item['currency'],
                unitMinor: $item['unit_minor'],
                status: $item['status'],
            );
        }

        return new SearchCommerceCatalogOutput(
            items: $items,
            nextCursor: $result['next_cursor'],
        );
    }
}
