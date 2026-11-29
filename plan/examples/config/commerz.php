<?php

declare(strict_types=1);

/**
 * Canonical Dual-Plane `axiomasoft/commerz` (`0.1.0`) configuration covering BOTH FlexCRM deployments
 * while obeying the strictly closed 8-key allowlist of `Commerz\Configuration\CommerzOptions::TOP_KEYS`:
 *   ['connection', 'table_prefix', 'stock', 'customers', 'plugins', 'disabled_plugins', 'operations', 'schema_scope'].
 *
 * Verified Real-Code Contracts (`ADR-064`, `P0.7`):
 * 1. Dependency Parity (`P0.7`): All 6 `axiomasoft/commerz-*` packages bumped to `"brick/math": "^1.0"`
 *    (unifying with `billium` on PHP `^8.6`; 0 `float` in money/FX/quotes).
 * 2. Strict `Commerz\Configuration\StockMode` Enum: ONLY TWO valid values exist:
 *    - `'inventory'` (`StockMode::Inventory->value`): checks physical SKU stock via `commerz-inventory`.
 *    - `'unlimited'` (`StockMode::Unlimited->value`): skips stock tracking (digital SaaS storefront / pure service).
 *    Values `'mixed'` and `'tracked'` DO NOT EXIST and fail `CommerzOptions::fromArray()`.
 * 3. Plane 1 — Central `flex1.ru` Storefront (`apps/control-plane/config/commerz.php`, `FLEXCRM_CELL=control-plane`):
 *    - `schema_scope => 'central'` (`Packman\Schema\Enums\SchemaScope::Central->value`), targeting `flexcrm_control`
 *      schema `billing` (`core + pricing + promotions + sales` + `ORD-01` `cmz_cart_placements`/`cmz_order_groups`).
 *    - `stock => 'unlimited'` (SaaS plans, vertical slots, AI credit add-ons).
 *    - HARD BAN ON `commerz-subscriptions`: Composer conflict rule + Deptrac Gate 1 + `'disabled_plugins' => ['commerz.subscriptions']`
 *      guarantee ZERO `commerz-subscriptions` tables or code in `apps/control-plane` (`billium-schedule` is sole SaaS subscription engine).
 * 4. Plane 2 — Tenant B2B Commerce (`apps/crm-core/config/commerz.php`, `FLEXCRM_CELL=crm-core`, default):
 *    - `schema_scope => 'tenant'` (`Packman\Schema\Enums\SchemaScope::Tenant->value`), deploying all 113 `cmz_*` tables
 *      (0 `tenant_id` columns, incl. `b2b_quote_requests`, `b2b_staged_quotes`, `b2b_negotiated_quotes` + tenant
 *      `commerz-subscriptions` for customer's own end-buyers) into tenant DB `acc_<hex>` schema `commerce`.
 *    - `stock => 'inventory'` (physical catalog + B2B quotes; digital SKUs handled via non-inventory Sellable policy).
 *    - Gated by Tariffler `slot = 'app:tenant_commerce'` (`commerce.*` feature flags); L2 holding isolation and
 *      FSBU 27/2021 FX immutability live on host `commerce.tcom_{company_stores,deal_quote_links,order_fx_snapshots}`
 *      (`ENABLE + FORCE RLS` via unified `flexcrm.*` GUCs).
 * 5. `packman.schema.auto_load_migrations = false` (`S21`) MUST be set in `config/packman.php`.
 * 6. Evaluates cleanly at `php artisan config:cache` time per cell (zero closures in returned array).
 */
if (env('FLEXCRM_CELL', 'crm-core') === 'control-plane') {
    // Plane 1: `apps/control-plane` Central `flex1.ru` Storefront (`flexcrm_control.billing`, ZERO `commerz-subscriptions`!).
    return [
        'connection' => env('COMMERZ_DB_CONNECTION', 'central_billing'),
        'table_prefix' => 'cmz_',
        // Strictly `'unlimited'` (`StockMode::Unlimited->value`) for SaaS plans, add-ons, and vertical app slots.
        'stock' => env('COMMERZ_STOCK_MODE', 'unlimited'),
        'customers' => \SaasBilling\Infrastructure\Commerz\ControlPlaneAccountCustomerDirectory::class,
        'plugins' => [
            \SaasBilling\Infrastructure\Commerz\Flex1StorefrontCommerzPlugin::class,
        ],
        // Explicit defense-in-depth alongside Composer `conflict` & Deptrac hard ban on `axiomasoft/commerz-subscriptions`.
        'disabled_plugins' => [
            'commerz.subscriptions',
        ],
        'operations' => [
            'receipt_ttl_days' => (int) env('COMMERZ_RECEIPT_TTL_DAYS', 30),
        ],
        'schema_scope' => 'central',
    ];
}

// Plane 2: `apps/crm-core/TenantCommerce` (`acc_<hex>.commerce`, 113 `cmz_*` tables + host `tcom_*` RLS overlays).
return [
    'connection' => env('COMMERZ_DB_CONNECTION', 'tenant'),
    'table_prefix' => 'cmz_',
    // Strictly `'inventory'` (`StockMode::Inventory->value`) or `'unlimited'`.
    'stock' => env('COMMERZ_STOCK_MODE', 'inventory'),
    'customers' => \TenantCommerce\Infrastructure\Commerz\TenantCrmCustomerDirectory::class,
    'plugins' => [
        \TenantCommerce\Infrastructure\Commerz\TenantCommerceCommerzPlugin::class,
    ],
    'disabled_plugins' => [],
    'operations' => [
        'receipt_ttl_days' => (int) env('COMMERZ_RECEIPT_TTL_DAYS', 30),
    ],
    'schema_scope' => 'tenant',
];
