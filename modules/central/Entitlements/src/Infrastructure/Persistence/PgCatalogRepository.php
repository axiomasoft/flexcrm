<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Entitlements\Domain\Contracts\CatalogRepository;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

/**
 * PostgreSQL 19 repository for Modular Tariff Catalog v2 (`entitlements.cp_catalog_*`, `ADR-N20`).
 *
 * Strictly bound to the `control_plane` connection (`flexcrm_control`).
 */
final readonly class PgCatalogRepository implements CatalogRepository
{
    /** @var Closure(): ConnectionInterface */
    private Closure $connectionResolver;

    /**
     * @param ConnectionInterface|Closure(): ConnectionInterface $connection
     */
    public function __construct(ConnectionInterface|Closure $connection)
    {
        $this->connectionResolver = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    public function findPublishedVersion(): ?array
    {
        $row = $this->db()->selectOne(<<<'SQL'
            SELECT id, version_number, schema_version, manifest_sha256, status, published_at, created_at
              FROM entitlements.cp_catalog_versions
             WHERE status = 'published'
             LIMIT 1
            SQL);

        return is_object($row) ? $this->mapVersionRow($row) : null;
    }

    public function findVersionByNumber(int $versionNumber): ?array
    {
        $row = $this->db()->selectOne(<<<'SQL'
            SELECT id, version_number, schema_version, manifest_sha256, status, published_at, created_at
              FROM entitlements.cp_catalog_versions
             WHERE version_number = ?
             LIMIT 1
            SQL, [$versionNumber]);

        return is_object($row) ? $this->mapVersionRow($row) : null;
    }

    public function findComponentsByVersion(string $catalogVersionId): array
    {
        $rows = $this->db()->select(<<<'SQL'
            SELECT id, catalog_version_id, slot_key, component_kind, title_ru, licensing_mode,
                   seat_dependency, tax_category, revenue_recognition, availability_status
              FROM entitlements.cp_catalog_components
             WHERE catalog_version_id = ?
             ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C"
            SQL, [$catalogVersionId]);

        if ($rows === []) {
            return [];
        }

        $componentIds = array_map(static fn (object $r): string => (string) $r->id, $rows);
        $editionsByComponent = $this->loadEditionsByComponentIds($componentIds);

        $result = [];
        foreach ($rows as $row) {
            $id = (string) $row->id;
            $slotKey = (string) $row->slot_key;
            $result[$slotKey] = [
                'id' => $id,
                'catalog_version_id' => (string) $row->catalog_version_id,
                'slot_key' => $slotKey,
                'component_kind' => (string) $row->component_kind,
                'title_ru' => (string) $row->title_ru,
                'licensing_mode' => (string) $row->licensing_mode,
                'seat_dependency' => (string) $row->seat_dependency,
                'tax_category' => (string) $row->tax_category,
                'revenue_recognition' => (string) $row->revenue_recognition,
                'availability_status' => (string) $row->availability_status,
                'editions' => $editionsByComponent[$id] ?? [],
            ];
        }

        return $result;
    }

    public function findComponentBySlot(string $catalogVersionId, string $slotKey): ?array
    {
        $row = $this->db()->selectOne(<<<'SQL'
            SELECT id, catalog_version_id, slot_key, component_kind, title_ru, licensing_mode,
                   seat_dependency, tax_category, revenue_recognition, availability_status
              FROM entitlements.cp_catalog_components
             WHERE catalog_version_id = ?
               AND slot_key = ?
             LIMIT 1
            SQL, [$catalogVersionId, $slotKey]);

        if (!is_object($row)) {
            return null;
        }

        $id = (string) $row->id;
        $editions = $this->loadEditionsByComponentIds([$id]);

        return [
            'id' => $id,
            'catalog_version_id' => (string) $row->catalog_version_id,
            'slot_key' => (string) $row->slot_key,
            'component_kind' => (string) $row->component_kind,
            'title_ru' => (string) $row->title_ru,
            'licensing_mode' => (string) $row->licensing_mode,
            'seat_dependency' => (string) $row->seat_dependency,
            'tax_category' => (string) $row->tax_category,
            'revenue_recognition' => (string) $row->revenue_recognition,
            'availability_status' => (string) $row->availability_status,
            'editions' => $editions[$id] ?? [],
        ];
    }

    public function upsertPublishedCatalog(
        array $version,
        array $components,
        array $cycleDiscounts = [],
        array $bundleDiscounts = [],
        array $featureAliases = [],
    ): void {
        $db = $this->db();
        $db->transaction(function () use ($db, $version, $components, $cycleDiscounts, $bundleDiscounts, $featureAliases): void {
            if ($version['status'] === 'published') {
                $db->statement(<<<'SQL'
                    UPDATE entitlements.cp_catalog_versions
                       SET status = 'archived'
                     WHERE status = 'published'
                       AND version_number <> ?
                    SQL, [$version['version_number']]);
            }

            $db->statement(<<<'SQL'
                INSERT INTO entitlements.cp_catalog_versions (
                    id, version_number, schema_version, manifest_sha256, status, published_at, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (version_number) DO UPDATE SET
                    manifest_sha256 = EXCLUDED.manifest_sha256,
                    status = EXCLUDED.status,
                    published_at = EXCLUDED.published_at
                SQL, [
                $version['id'],
                $version['version_number'],
                $version['schema_version'],
                $version['manifest_sha256'],
                $version['status'],
                $version['published_at'],
                $version['created_at'],
            ]);

            $versionRow = $db->selectOne(
                'SELECT id FROM entitlements.cp_catalog_versions WHERE version_number = ?',
                [$version['version_number']],
            );
            $versionId = is_object($versionRow) ? (string) $versionRow->id : $version['id'];

            foreach ($components as $component) {
                $db->statement(<<<'SQL'
                    INSERT INTO entitlements.cp_catalog_components (
                        id, catalog_version_id, slot_key, component_kind, title_ru,
                        licensing_mode, seat_dependency, tax_category, revenue_recognition, availability_status
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON CONFLICT (catalog_version_id, slot_key) DO UPDATE SET
                        component_kind = EXCLUDED.component_kind,
                        title_ru = EXCLUDED.title_ru,
                        licensing_mode = EXCLUDED.licensing_mode,
                        seat_dependency = EXCLUDED.seat_dependency,
                        tax_category = EXCLUDED.tax_category,
                        revenue_recognition = EXCLUDED.revenue_recognition,
                        availability_status = EXCLUDED.availability_status
                    SQL, [
                    $component['id'],
                    $versionId,
                    $component['slot_key'],
                    $component['component_kind'],
                    $component['title_ru'],
                    $component['licensing_mode'],
                    $component['seat_dependency'],
                    $component['tax_category'],
                    $component['revenue_recognition'],
                    $component['availability_status'],
                ]);

                $compRow = $db->selectOne(
                    'SELECT id FROM entitlements.cp_catalog_components WHERE catalog_version_id = ? AND slot_key = ?',
                    [$versionId, $component['slot_key']],
                );
                $componentId = is_object($compRow) ? (string) $compRow->id : $component['id'];

                foreach ($component['editions'] as $edition) {
                    $db->statement(<<<'SQL'
                        INSERT INTO entitlements.cp_component_editions (
                            id, component_id, edition_code, currency, billing_cycles, flat_fee_minor,
                            tier_mode, min_qty, max_qty, unit_step, features_json, limits_json
                        ) VALUES (?, ?, ?, ?, ?::text[], ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb)
                        ON CONFLICT (component_id, edition_code) DO UPDATE SET
                            currency = EXCLUDED.currency,
                            billing_cycles = EXCLUDED.billing_cycles,
                            flat_fee_minor = EXCLUDED.flat_fee_minor,
                            tier_mode = EXCLUDED.tier_mode,
                            min_qty = EXCLUDED.min_qty,
                            max_qty = EXCLUDED.max_qty,
                            unit_step = EXCLUDED.unit_step,
                            features_json = EXCLUDED.features_json,
                            limits_json = EXCLUDED.limits_json
                        SQL, [
                        $edition['id'],
                        $componentId,
                        $edition['edition_code'],
                        $edition['currency'],
                        self::encodePgTextArray($edition['billing_cycles']),
                        $edition['flat_fee_minor'],
                        $edition['tier_mode'],
                        $edition['min_qty'],
                        $edition['max_qty'],
                        $edition['unit_step'],
                        json_encode($edition['features_json'] === [] ? (object) [] : $edition['features_json'], JSON_THROW_ON_ERROR),
                        json_encode($edition['limits_json'] === [] ? (object) [] : $edition['limits_json'], JSON_THROW_ON_ERROR),
                    ]);

                    $edRow = $db->selectOne(
                        'SELECT id FROM entitlements.cp_component_editions WHERE component_id = ? AND edition_code = ?',
                        [$componentId, $edition['edition_code']],
                    );
                    $editionId = is_object($edRow) ? (string) $edRow->id : $edition['id'];

                    $db->statement('DELETE FROM entitlements.cp_price_bands WHERE edition_id = ?', [$editionId]);
                    foreach ($edition['price_bands'] as $band) {
                        $db->statement(<<<'SQL'
                            INSERT INTO entitlements.cp_price_bands (id, edition_id, band_range, unit_price_minor)
                            VALUES (?, ?, ?::int4range, ?)
                            SQL, [
                            $band['id'],
                            $editionId,
                            $band['band_range'],
                            $band['unit_price_minor'],
                        ]);
                    }
                }
            }

            foreach ($cycleDiscounts as $billingCycle => $discount) {
                $db->statement(<<<'SQL'
                    INSERT INTO entitlements.cp_cycle_discounts (
                        id, catalog_version_id, billing_cycle, months_multiplier, discount_bps
                    ) VALUES (?, ?, ?, ?, ?)
                    ON CONFLICT (catalog_version_id, billing_cycle) DO UPDATE SET
                        months_multiplier = EXCLUDED.months_multiplier,
                        discount_bps = EXCLUDED.discount_bps
                    SQL, [
                    UuidV7::generate(),
                    $versionId,
                    $billingCycle,
                    $discount['months_multiplier'],
                    $discount['discount_bps'],
                ]);
            }

            foreach ($bundleDiscounts as $bundle) {
                $db->statement(<<<'SQL'
                    INSERT INTO entitlements.cp_bundle_discounts (
                        id, catalog_version_id, bundle_code, min_distinct_apps, eligible_slot_pattern, discount_bps, priority
                    ) VALUES (?, ?, ?, ?, ?, ?, ?)
                    ON CONFLICT (catalog_version_id, bundle_code) DO UPDATE SET
                        min_distinct_apps = EXCLUDED.min_distinct_apps,
                        eligible_slot_pattern = EXCLUDED.eligible_slot_pattern,
                        discount_bps = EXCLUDED.discount_bps,
                        priority = EXCLUDED.priority
                    SQL, [
                    UuidV7::generate(),
                    $versionId,
                    $bundle['bundle_code'],
                    $bundle['min_distinct_apps'],
                    $bundle['eligible_slot_pattern'],
                    $bundle['discount_bps'],
                    $bundle['priority'],
                ]);
            }

            foreach ($featureAliases as $legacyKey => $canonicalKey) {
                $db->statement(<<<'SQL'
                    INSERT INTO entitlements.cp_feature_key_aliases (legacy_key, canonical_key, deprecated_in)
                    VALUES (?, ?, '2.0')
                    ON CONFLICT (legacy_key) DO UPDATE SET
                        canonical_key = EXCLUDED.canonical_key
                    SQL, [$legacyKey, $canonicalKey]);
            }
        });
    }

    public function resolveFeatureAlias(string $featureKey): string
    {
        $row = $this->db()->selectOne(
            'SELECT canonical_key FROM entitlements.cp_feature_key_aliases WHERE legacy_key = ? LIMIT 1',
            [$featureKey],
        );

        return is_object($row) && is_string($row->canonical_key ?? null)
            ? $row->canonical_key
            : $featureKey;
    }

    /**
     * Loads and validates `architecture/catalogs/tariff-catalog.v2.json` into domain records (zero float).
     *
     * @return array{
     *     version: array{id: string, version_number: int, schema_version: string, manifest_sha256: string, status: string, published_at: ?string, created_at: string},
     *     components: list<array{
     *         id: string, catalog_version_id: string, slot_key: string, component_kind: string, title_ru: string,
     *         licensing_mode: string, seat_dependency: string, tax_category: string, revenue_recognition: string, availability_status: string,
     *         editions: list<array{
     *             id: string, component_id: string, edition_code: string, currency: string, billing_cycles: list<string>,
     *             flat_fee_minor: int, tier_mode: string, min_qty: int, max_qty: ?int, unit_step: int,
     *             features_json: array<string, bool>, limits_json: array<string, int|null>,
     *             price_bands: list<array{id: string, edition_id: string, band_range: string, min_qty: int, max_qty: ?int, unit_price_minor: int}>
     *         }>
     *     }>,
     *     cycle_discounts: array<string, array{months_multiplier: int, discount_bps: int}>,
     *     bundle_discounts: list<array{bundle_code: string, min_distinct_apps: int, eligible_slot_pattern: string, discount_bps: int, priority: int}>,
     *     feature_aliases: array<string, string>
     * }
     */
    public static function loadCatalogManifestFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException(sprintf('Tariff catalog v2 file not found: %s', $path));
        }

        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            throw new RuntimeException(sprintf('Tariff catalog v2 file is empty: %s', $path));
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Tariff catalog v2 must decode to a JSON object.');
        }

        ZeroFloatAssertion::assertNoFloatsRecursive($decoded);

        $nowIso = gmdate('Y-m-d\TH:i:s\Z');
        $versionId = UuidV7::generate();

        $version = [
            'id' => $versionId,
            'version_number' => (int) ($decoded['version_number'] ?? 2),
            'schema_version' => (string) ($decoded['schema_version'] ?? '2.0'),
            'manifest_sha256' => hash('sha256', $raw),
            'status' => 'published',
            'published_at' => $nowIso,
            'created_at' => $nowIso,
        ];

        $components = [];
        /** @var list<array<string, mixed>> $rawComponents */
        $rawComponents = is_array($decoded['components'] ?? null) ? $decoded['components'] : [];
        foreach ($rawComponents as $comp) {
            $componentId = UuidV7::generate();
            $editions = [];
            /** @var list<array<string, mixed>> $rawEditions */
            $rawEditions = is_array($comp['editions'] ?? null) ? $comp['editions'] : [];
            foreach ($rawEditions as $ed) {
                $editionId = UuidV7::generate();
                $bands = [];
                /** @var list<array<string, mixed>> $rawBands */
                $rawBands = is_array($ed['price_bands'] ?? null) ? $ed['price_bands'] : [];
                foreach ($rawBands as $band) {
                    $bands[] = [
                        'id' => UuidV7::generate(),
                        'edition_id' => $editionId,
                        'band_range' => (string) $band['band_range'],
                        'min_qty' => (int) $band['min_qty'],
                        'max_qty' => isset($band['max_qty']) ? (int) $band['max_qty'] : null,
                        'unit_price_minor' => (int) $band['unit_price_minor'],
                    ];
                }

                /** @var list<string> $billingCycles */
                $billingCycles = array_values(array_map('strval', is_array($ed['billing_cycles'] ?? null) ? $ed['billing_cycles'] : ['monthly', 'quarterly', 'annual']));

                /** @var array<string, bool> $featuresJson */
                $featuresJson = [];
                if (is_array($ed['features'] ?? null)) {
                    foreach ($ed['features'] as $fk => $fv) {
                        $featuresJson[(string) $fk] = (bool) $fv;
                    }
                }

                /** @var array<string, int|null> $limitsJson */
                $limitsJson = [];
                if (is_array($ed['limits'] ?? null)) {
                    foreach ($ed['limits'] as $lk => $lv) {
                        $limitsJson[(string) $lk] = $lv === null ? null : (int) $lv;
                    }
                }

                $editions[] = [
                    'id' => $editionId,
                    'component_id' => $componentId,
                    'edition_code' => (string) $ed['edition_code'],
                    'currency' => (string) ($ed['currency'] ?? 'RUB'),
                    'billing_cycles' => $billingCycles,
                    'flat_fee_minor' => (int) ($ed['flat_fee_minor'] ?? 0),
                    'tier_mode' => (string) $ed['tier_mode'],
                    'min_qty' => (int) ($ed['min_qty'] ?? 1),
                    'max_qty' => isset($ed['max_qty']) ? (int) $ed['max_qty'] : null,
                    'unit_step' => (int) ($ed['unit_step'] ?? 1),
                    'features_json' => $featuresJson,
                    'limits_json' => $limitsJson,
                    'price_bands' => $bands,
                ];
            }

            $components[] = [
                'id' => $componentId,
                'catalog_version_id' => $versionId,
                'slot_key' => (string) $comp['slot_key'],
                'component_kind' => (string) $comp['component_kind'],
                'title_ru' => (string) $comp['title_ru'],
                'licensing_mode' => (string) $comp['licensing_mode'],
                'seat_dependency' => (string) $comp['seat_dependency'],
                'tax_category' => (string) $comp['tax_category'],
                'revenue_recognition' => (string) $comp['revenue_recognition'],
                'availability_status' => (string) ($comp['availability_status'] ?? 'ga'),
                'editions' => $editions,
            ];
        }

        /** @var array<string, array{months_multiplier: int, discount_bps: int}> $cycleDiscounts */
        $cycleDiscounts = [];
        if (is_array($decoded['cycle_discounts'] ?? null)) {
            foreach ($decoded['cycle_discounts'] as $cycle => $spec) {
                if (is_array($spec)) {
                    $cycleDiscounts[(string) $cycle] = [
                        'months_multiplier' => (int) $spec['months_multiplier'],
                        'discount_bps' => (int) $spec['discount_bps'],
                    ];
                }
            }
        }

        /** @var list<array{bundle_code: string, min_distinct_apps: int, eligible_slot_pattern: string, discount_bps: int, priority: int}> $bundleDiscounts */
        $bundleDiscounts = [];
        if (is_array($decoded['bundle_discounts'] ?? null)) {
            foreach ($decoded['bundle_discounts'] as $bundle) {
                if (is_array($bundle)) {
                    $bundleDiscounts[] = [
                        'bundle_code' => (string) $bundle['bundle_code'],
                        'min_distinct_apps' => (int) $bundle['min_distinct_apps'],
                        'eligible_slot_pattern' => (string) ($bundle['eligible_slot_pattern'] ?? '^app:'),
                        'discount_bps' => (int) $bundle['discount_bps'],
                        'priority' => (int) ($bundle['priority'] ?? 100),
                    ];
                }
            }
        }

        /** @var array<string, string> $featureAliases */
        $featureAliases = [];
        if (is_array($decoded['feature_key_aliases'] ?? null)) {
            foreach ($decoded['feature_key_aliases'] as $legacy => $canonical) {
                $featureAliases[(string) $legacy] = (string) $canonical;
            }
        }

        return [
            'version' => $version,
            'components' => $components,
            'cycle_discounts' => $cycleDiscounts,
            'bundle_discounts' => $bundleDiscounts,
            'feature_aliases' => $featureAliases,
        ];
    }

    /**
     * @param list<string> $componentIds
     * @return array<string, list<array{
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
     *     price_bands: list<array{id: string, edition_id: string, band_range: string, min_qty: int, max_qty: ?int, unit_price_minor: int}>
     * }>>
     */
    private function loadEditionsByComponentIds(array $componentIds): array
    {
        if ($componentIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($componentIds), '?'));
        $editionRows = $this->db()->select(
            "SELECT id, component_id, edition_code, currency, billing_cycles::text AS billing_cycles_text,
                    flat_fee_minor, tier_mode, min_qty, max_qty, unit_step, features_json::text AS features_text,
                    limits_json::text AS limits_text
               FROM entitlements.cp_component_editions
              WHERE component_id IN ({$placeholders})
              ORDER BY edition_code ASC",
            $componentIds,
        );

        if ($editionRows === []) {
            return [];
        }

        $editionIds = array_map(static fn (object $r): string => (string) $r->id, $editionRows);
        $bandPlaceholders = implode(', ', array_fill(0, count($editionIds), '?'));
        $bandRows = $this->db()->select(
            "SELECT id, edition_id, band_range::text AS band_range_text,
                    pg_catalog.lower(band_range) AS lower_bound,
                    pg_catalog.upper(band_range) AS upper_bound,
                    pg_catalog.upper_inc(band_range) AS upper_inc,
                    unit_price_minor
               FROM entitlements.cp_price_bands
              WHERE edition_id IN ({$bandPlaceholders})
              ORDER BY pg_catalog.lower(band_range) ASC",
            $editionIds,
        );

        $bandsByEdition = [];
        foreach ($bandRows as $bandRow) {
            $edId = (string) $bandRow->edition_id;
            $upper = $bandRow->upper_bound;
            $upperInc = (bool) $bandRow->upper_inc;
            $maxQty = $upper === null ? null : ($upperInc ? (int) $upper : ((int) $upper) - 1);
            $bandsByEdition[$edId][] = [
                'id' => (string) $bandRow->id,
                'edition_id' => $edId,
                'band_range' => (string) $bandRow->band_range_text,
                'min_qty' => (int) $bandRow->lower_bound,
                'max_qty' => $maxQty,
                'unit_price_minor' => (int) $bandRow->unit_price_minor,
            ];
        }

        $grouped = [];
        foreach ($editionRows as $edRow) {
            $edId = (string) $edRow->id;
            $compId = (string) $edRow->component_id;
            /** @var array<string, bool> $features */
            $features = json_decode((string) $edRow->features_text, true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, int|null> $limits */
            $limits = json_decode((string) $edRow->limits_text, true, 512, JSON_THROW_ON_ERROR);

            $grouped[$compId][] = [
                'id' => $edId,
                'component_id' => $compId,
                'edition_code' => (string) $edRow->edition_code,
                'currency' => trim((string) $edRow->currency),
                'billing_cycles' => self::decodePgTextArray((string) $edRow->billing_cycles_text),
                'flat_fee_minor' => (int) $edRow->flat_fee_minor,
                'tier_mode' => (string) $edRow->tier_mode,
                'min_qty' => (int) $edRow->min_qty,
                'max_qty' => $edRow->max_qty === null ? null : (int) $edRow->max_qty,
                'unit_step' => (int) $edRow->unit_step,
                'features_json' => $features,
                'limits_json' => $limits,
                'price_bands' => $bandsByEdition[$edId] ?? [],
            ];
        }

        return $grouped;
    }

    /**
     * @return array{
     *     id: string,
     *     version_number: int,
     *     schema_version: string,
     *     manifest_sha256: string,
     *     status: string,
     *     published_at: ?string,
     *     created_at: string
     * }
     */
    private function mapVersionRow(object $row): array
    {
        /** @var stdClass $row */
        return [
            'id' => (string) $row->id,
            'version_number' => (int) $row->version_number,
            'schema_version' => (string) $row->schema_version,
            'manifest_sha256' => (string) $row->manifest_sha256,
            'status' => (string) $row->status,
            'published_at' => $row->published_at !== null ? (string) $row->published_at : null,
            'created_at' => (string) $row->created_at,
        ];
    }

    /**
     * @param list<string> $values
     */
    private static function encodePgTextArray(array $values): string
    {
        $escaped = array_map(
            static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"',
            $values,
        );

        return '{'.implode(',', $escaped).'}';
    }

    /**
     * @return list<string>
     */
    private static function decodePgTextArray(string $pgArray): array
    {
        $trimmed = trim($pgArray);
        if ($trimmed === '' || $trimmed === '{}') {
            return [];
        }
        $inner = trim($trimmed, '{}');
        if ($inner === '') {
            return [];
        }

        $items = array_map(
            static fn (string $s): string => trim($s, '"'),
            explode(',', $inner),
        );

        return array_values(array_filter($items, static fn (string $s): bool => $s !== ''));
    }

    private function db(): ConnectionInterface
    {
        return ($this->connectionResolver)();
    }
}
