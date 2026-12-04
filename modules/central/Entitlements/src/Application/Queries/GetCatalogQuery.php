<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Entitlements\Domain\Contracts\CatalogRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetCatalogInput
{
    public function __construct(
        public ?int $versionNumber = null,
        public ?string $slotKey = null,
    ) {}
}

final readonly class CatalogPriceBandItem
{
    public function __construct(
        public string $bandRange,
        public int $minQty,
        public ?int $maxQty,
        public int $unitPriceMinor,
    ) {}
}

final readonly class CatalogEditionItem
{
    /**
     * @param list<string> $billingCycles
     * @param array<string, bool> $features
     * @param list<CatalogPriceBandItem> $priceBands
     */
    public function __construct(
        public string $editionCode,
        public string $currency,
        public array $billingCycles,
        public int $flatFeeMinor,
        public string $tierMode,
        public int $minQty,
        public ?int $maxQty,
        public int $unitStep,
        public array $features,
        public array $priceBands,
    ) {}
}

final readonly class CatalogComponentItem
{
    /**
     * @param list<CatalogEditionItem> $editions
     */
    public function __construct(
        public string $slotKey,
        public string $componentKind,
        public string $titleRu,
        public string $licensingMode,
        public string $seatDependency,
        public string $taxCategory,
        public string $revenueRecognition,
        public string $availabilityStatus,
        public array $editions,
    ) {}
}

final readonly class GetCatalogOutput
{
    /**
     * @param list<CatalogComponentItem> $components
     */
    public function __construct(
        public int $versionNumber,
        public string $schemaVersion,
        public string $manifestSha256,
        public array $components,
    ) {}
}

#[Operation(
    id: 'entitlements.catalog.get',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Get the published Modular Tariff v2 catalog of base plans, app slots, editions, and price bands.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/entitlements/catalog')]
#[ExposeMcp(
    name: 'tariffs_get_catalog',
    description: 'Read the published modular tariff catalog including base plans, app slots, addons, and price tiers.',
    readOnlyHint: true,
)]
#[RequiresPermission('entitlements.catalog.view')]
final readonly class GetCatalogQuery
{
    public function __construct(
        private CatalogRepository $catalog,
    ) {}

    #[\NoDiscard]
    public function execute(GetCatalogInput $in, OperationContext $ctx): GetCatalogOutput
    {
        $version = $in->versionNumber !== null
            ? $this->catalog->findVersionByNumber($in->versionNumber)
            : $this->catalog->findPublishedVersion();

        if ($version === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'entitlements.catalog_not_found',
                detail: 'No matching tariff catalog version is published.',
            );
        }

        $componentRecords = ($in->slotKey !== null && $in->slotKey !== '')
            ? (($single = $this->catalog->findComponentBySlot($version['id'], $in->slotKey)) !== null ? [$single] : [])
            : array_values($this->catalog->findComponentsByVersion($version['id']));

        $items = [];
        foreach ($componentRecords as $comp) {
            $editions = [];
            foreach ($comp['editions'] as $ed) {
                $bands = [];
                foreach ($ed['price_bands'] as $band) {
                    $bands[] = new CatalogPriceBandItem(
                        bandRange: $band['band_range'],
                        minQty: $band['min_qty'],
                        maxQty: $band['max_qty'],
                        unitPriceMinor: $band['unit_price_minor'],
                    );
                }

                $editions[] = new CatalogEditionItem(
                    editionCode: $ed['edition_code'],
                    currency: $ed['currency'],
                    billingCycles: $ed['billing_cycles'],
                    flatFeeMinor: $ed['flat_fee_minor'],
                    tierMode: $ed['tier_mode'],
                    minQty: $ed['min_qty'],
                    maxQty: $ed['max_qty'],
                    unitStep: $ed['unit_step'],
                    features: $ed['features_json'],
                    priceBands: $bands,
                );
            }

            $items[] = new CatalogComponentItem(
                slotKey: $comp['slot_key'],
                componentKind: $comp['component_kind'],
                titleRu: $comp['title_ru'],
                licensingMode: $comp['licensing_mode'],
                seatDependency: $comp['seat_dependency'],
                taxCategory: $comp['tax_category'],
                revenueRecognition: $comp['revenue_recognition'],
                availabilityStatus: $comp['availability_status'],
                editions: $editions,
            );
        }

        return new GetCatalogOutput(
            versionNumber: $version['version_number'],
            schemaVersion: $version['schema_version'],
            manifestSha256: $version['manifest_sha256'],
            components: $items,
        );
    }
}
