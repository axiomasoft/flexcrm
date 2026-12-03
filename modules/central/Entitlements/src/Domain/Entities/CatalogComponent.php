<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain\Entities;

use InvalidArgumentException;

/**
 * Immutable domain entity representing a Modular Tariff Catalog v2 component slot (`CF-12`, `ADR-N20`).
 */
final readonly class CatalogComponent
{
    public const string SLOT_KEY_PATTERN = '/\A(?:plan:base|(?:app|addon|pack):[a-z][a-z0-9_]{1,47})\z/';

    /** @var list<string> */
    public const array VALID_KINDS = ['base_plan', 'app_module', 'resource_addon', 'usage_pack'];

    /** @var list<string> */
    public const array VALID_LICENSING_MODES = [
        'per_seat_subset',
        'per_seat_standalone',
        'account_flat',
        'hybrid_base_plus_seats',
    ];

    /** @var list<string> */
    public const array VALID_SEAT_DEPENDENCIES = [
        'requires_base_seat',
        'standalone_external_allowed',
        'none',
    ];

    /** @var list<string> */
    public const array VALID_TAX_CATEGORIES = [
        'ru_registry_software_license',
        'taxable_standard_service',
        'usage_metered_pool',
    ];

    /** @var list<string> */
    public const array VALID_REVENUE_RECOGNITIONS = [
        'ratable_over_period',
        'upon_consumption',
    ];

    /** @var list<string> */
    public const array VALID_AVAILABILITY_STATUSES = [
        'ga',
        'beta',
        'reserved_seam',
        'planned',
        'deprecated',
    ];

    /**
     * @param list<array{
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
     * }> $editions
     */
    public function __construct(
        public string $id,
        public string $catalogVersionId,
        public string $slotKey,
        public string $componentKind,
        public string $titleRu,
        public string $licensingMode,
        public string $seatDependency,
        public string $taxCategory,
        public string $revenueRecognition,
        public string $availabilityStatus = 'ga',
        public array $editions = [],
    ) {
        if (preg_match(self::SLOT_KEY_PATTERN, $slotKey) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid tariff slot_key "%s" (CF-12).', $slotKey));
        }
        if (!in_array($componentKind, self::VALID_KINDS, true)) {
            throw new InvalidArgumentException(sprintf('Invalid component_kind "%s".', $componentKind));
        }
        if (!in_array($licensingMode, self::VALID_LICENSING_MODES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid licensing_mode "%s".', $licensingMode));
        }
        if (!in_array($seatDependency, self::VALID_SEAT_DEPENDENCIES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid seat_dependency "%s".', $seatDependency));
        }
        if (!self::isValidModeDependencyPair($licensingMode, $seatDependency)) {
            throw new InvalidArgumentException(sprintf(
                'Incompatible licensing_mode "%s" and seat_dependency "%s".',
                $licensingMode,
                $seatDependency,
            ));
        }
        if (!in_array($taxCategory, self::VALID_TAX_CATEGORIES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid tax_category "%s".', $taxCategory));
        }
        if (!in_array($revenueRecognition, self::VALID_REVENUE_RECOGNITIONS, true)) {
            throw new InvalidArgumentException(sprintf('Invalid revenue_recognition "%s".', $revenueRecognition));
        }
        if (!in_array($availabilityStatus, self::VALID_AVAILABILITY_STATUSES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid availability_status "%s".', $availabilityStatus));
        }
    }

    public static function isValidModeDependencyPair(string $licensingMode, string $seatDependency): bool
    {
        return match ($licensingMode) {
            'per_seat_subset' => $seatDependency === 'requires_base_seat',
            'per_seat_standalone' => $seatDependency === 'standalone_external_allowed',
            'account_flat' => $seatDependency === 'none',
            'hybrid_base_plus_seats' => in_array($seatDependency, ['requires_base_seat', 'standalone_external_allowed'], true),
            default => false,
        };
    }

    public function requiresBaseSeat(): bool
    {
        return $this->seatDependency === 'requires_base_seat' && $this->slotKey !== 'plan:base';
    }

    public function isReservedSeam(): bool
    {
        return $this->availabilityStatus === 'reserved_seam';
    }

    /**
     * @param array{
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
     *     editions: list<array{
     *         id: string,
     *         component_id: string,
     *         edition_code: string,
     *         currency: string,
     *         billing_cycles: list<string>,
     *         flat_fee_minor: int,
     *         tier_mode: string,
     *         min_qty: int,
     *         max_qty: ?int,
     *         unit_step: int,
     *         features_json: array<string, bool>,
     *         limits_json: array<string, int|null>,
     *         price_bands: list<array{id: string, edition_id: string, band_range: string, min_qty: int, max_qty: ?int, unit_price_minor: int}>
     *     }>
     * } $record
     */
    public static function fromRecord(array $record): self
    {
        return new self(
            id: $record['id'],
            catalogVersionId: $record['catalog_version_id'],
            slotKey: $record['slot_key'],
            componentKind: $record['component_kind'],
            titleRu: $record['title_ru'],
            licensingMode: $record['licensing_mode'],
            seatDependency: $record['seat_dependency'],
            taxCategory: $record['tax_category'],
            revenueRecognition: $record['revenue_recognition'],
            availabilityStatus: $record['availability_status'],
            editions: $record['editions'],
        );
    }

    /**
     * @return array{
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
     *     editions: list<array{
     *         id: string,
     *         component_id: string,
     *         edition_code: string,
     *         currency: string,
     *         billing_cycles: list<string>,
     *         flat_fee_minor: int,
     *         tier_mode: string,
     *         min_qty: int,
     *         max_qty: ?int,
     *         unit_step: int,
     *         features_json: array<string, bool>,
     *         limits_json: array<string, int|null>,
     *         price_bands: list<array{id: string, edition_id: string, band_range: string, min_qty: int, max_qty: ?int, unit_price_minor: int}>
     *     }>
     * }
     */
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'catalog_version_id' => $this->catalogVersionId,
            'slot_key' => $this->slotKey,
            'component_kind' => $this->componentKind,
            'title_ru' => $this->titleRu,
            'licensing_mode' => $this->licensingMode,
            'seat_dependency' => $this->seatDependency,
            'tax_category' => $this->taxCategory,
            'revenue_recognition' => $this->revenueRecognition,
            'availability_status' => $this->availabilityStatus,
            'editions' => $this->editions,
        ];
    }
}
