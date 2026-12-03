<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain\Contracts;

/**
 * Persistence contract for Modular Tariff Catalog v2 (`entitlements.cp_catalog_*`, `ADR-N20`, `CF-12`).
 *
 * @phpstan-type PriceBandRecord array{
 *     id: string,
 *     edition_id: string,
 *     band_range: string,
 *     min_qty: int,
 *     max_qty: ?int,
 *     unit_price_minor: int
 * }
 * @phpstan-type ComponentEditionRecord array{
 *     id: string,
 *     component_id: string,
 *     edition_code: string,
 *     currency: string,
 *     billing_cycles: list<string>,
 *     flat_fee_minor: int,
 *     tier_mode: string,
 *     min_qty: int,
 *     max_qty: ?int,
 *     unit_step: int,
 *     features_json: array<string, bool>,
 *     limits_json: array<string, int|null>,
 *     price_bands: list<PriceBandRecord>
 * }
 * @phpstan-type CatalogComponentRecord array{
 *     id: string,
 *     catalog_version_id: string,
 *     slot_key: string,
 *     component_kind: string,
 *     title_ru: string,
 *     licensing_mode: string,
 *     seat_dependency: string,
 *     tax_category: string,
 *     revenue_recognition: string,
 *     availability_status: string,
 *     editions: list<ComponentEditionRecord>
 * }
 * @phpstan-type CatalogVersionRecord array{
 *     id: string,
 *     version_number: int,
 *     schema_version: string,
 *     manifest_sha256: string,
 *     status: string,
 *     published_at: ?string,
 *     created_at: string
 * }
 */
interface CatalogRepository
{
    /**
     * @return CatalogVersionRecord|null
     */
    public function findPublishedVersion(): ?array;

    /**
     * @return CatalogVersionRecord|null
     */
    public function findVersionByNumber(int $versionNumber): ?array;

    /**
     * @return array<string, CatalogComponentRecord> Keyed by canonical `slot_key`
     */
    public function findComponentsByVersion(string $catalogVersionId): array;

    /**
     * @return CatalogComponentRecord|null
     */
    public function findComponentBySlot(string $catalogVersionId, string $slotKey): ?array;

    /**
     * @param CatalogVersionRecord $version
     * @param list<CatalogComponentRecord> $components
     * @param array<string, array{months_multiplier: int, discount_bps: int}> $cycleDiscounts
     * @param list<array{bundle_code: string, min_distinct_apps: int, eligible_slot_pattern: string, discount_bps: int, priority: int}> $bundleDiscounts
     * @param array<string, string> $featureAliases
     */
    public function upsertPublishedCatalog(
        array $version,
        array $components,
        array $cycleDiscounts = [],
        array $bundleDiscounts = [],
        array $featureAliases = [],
    ): void;

    public function resolveFeatureAlias(string $featureKey): string;
}
