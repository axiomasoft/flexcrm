<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\MigrationSession;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 4).'/modules/central/Entitlements/src/Infrastructure/Database/MigrationSession.php';

/**
 * E6.4 — Plane 1 Control Plane DDL (`flexcrm_control.entitlements.*`):
 * Modular Tariff Catalog v2 (`cp_catalog_versions`, `cp_catalog_components`, `cp_component_editions`,
 * `cp_price_bands` with `EXCLUDE USING gist`, `cp_cycle_discounts`, `cp_bundle_discounts`, `cp_feature_key_aliases`),
 * authoritative `cp_account_seat_pools` + trigger `entitlements.enforce_subset_base_seat_cap()`,
 * and `cp_seat_allocations` with PG 19 `ON CONFLICT DO SELECT FOR UPDATE` support and ADR-N39 `pool_epoch` proofs.
 *
 * Strictly zero vendor migrations (`S21`) and `ENABLE + FORCE ROW LEVEL SECURITY` with 4 InitPlan policies (`S08`).
 */
return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db instanceof Connection) {
            MigrationSession::enter($db);
        }

        $this->upControlPlane($db);

        $db->unprepared('RESET ROLE;');
    }

    public function down(): void
    {
        $connection = $this->getConnection() ?? 'control_plane';
        MigrationDownGuard::assertAllowed($connection);
        $db = DB::connection($connection);
        if ($db instanceof Connection) {
            MigrationSession::enter($db);
        }

        $this->downControlPlane($db);

        $db->unprepared('RESET ROLE;');
    }

    public function upControlPlane(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS entitlements;
            CREATE SCHEMA IF NOT EXISTS ext;
            CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;

            SET LOCAL search_path = pg_catalog, entitlements, ext, pg_temp;

            CREATE TABLE IF NOT EXISTS entitlements.cp_signing_keys (
                key_id          text        PRIMARY KEY CHECK (key_id ~ '^flexcrm:ed25519:[0-9]{4}-[0-9]{2}:[a-z0-9_-]+$'),
                purpose         text        NOT NULL CHECK (purpose IN ('entitlement_snapshot', 'seat_custody', 'billable_feed', 'template_digest')),
                public_key_hex  char(64)    NOT NULL CHECK (public_key_hex ~ '^[0-9a-f]{64}$'),
                secret_ref      text        NOT NULL CHECK (secret_ref LIKE 'secret://%'),
                status          text        NOT NULL CHECK (status IN ('active', 'verify_only', 'revoked')),
                activated_at    timestamptz NOT NULL,
                retired_at      timestamptz CHECK (retired_at IS NULL OR retired_at >= activated_at),
                created_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );

            DO $$
            DECLARE
                v_conname text;
            BEGIN
                SELECT c.conname
                  INTO v_conname
                  FROM pg_catalog.pg_constraint c
                  JOIN pg_catalog.pg_class t ON t.oid = c.conrelid
                  JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
                 WHERE n.nspname = 'entitlements'
                   AND t.relname = 'cp_signing_keys'
                   AND c.contype = 'c'
                   AND pg_catalog.pg_get_constraintdef(c.oid) LIKE '%purpose%'
                 LIMIT 1;

                IF v_conname IS NOT NULL THEN
                    EXECUTE pg_catalog.format('ALTER TABLE entitlements.cp_signing_keys DROP CONSTRAINT %I', v_conname);
                END IF;

                IF NOT EXISTS (
                    SELECT 1
                      FROM pg_catalog.pg_constraint c
                      JOIN pg_catalog.pg_class t ON t.oid = c.conrelid
                      JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
                     WHERE n.nspname = 'entitlements'
                       AND t.relname = 'cp_signing_keys'
                       AND c.conname = 'chk_cp_signing_keys_purpose'
                ) THEN
                    ALTER TABLE entitlements.cp_signing_keys
                        ADD CONSTRAINT chk_cp_signing_keys_purpose
                        CHECK (purpose IN ('entitlement_snapshot', 'seat_custody', 'billable_feed', 'template_digest'));
                END IF;
            END $$;

            CREATE TABLE IF NOT EXISTS entitlements.cp_catalog_versions (
                id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                version_number  integer     NOT NULL UNIQUE CHECK (version_number > 0),
                schema_version  text        NOT NULL DEFAULT '2.0' CHECK (schema_version = '2.0'),
                manifest_sha256 char(64)    NOT NULL UNIQUE CHECK (manifest_sha256 ~ '^[0-9a-f]{64}$'),
                status          text        NOT NULL CHECK (status IN ('draft', 'published', 'archived')),
                published_at    timestamptz NULL,
                created_at      timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE UNIQUE INDEX IF NOT EXISTS uq_cp_catalog_versions_single_published
                ON entitlements.cp_catalog_versions (status) WHERE status = 'published';

            CREATE TABLE IF NOT EXISTS entitlements.cp_catalog_components (
                id                  uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                catalog_version_id  uuid    NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE RESTRICT,
                slot_key            text    COLLATE "C" NOT NULL CHECK (slot_key ~ '^(plan:base|(app|addon|pack):[a-z][a-z0-9_]{1,47})$'),
                component_kind      text    NOT NULL CHECK (component_kind IN ('base_plan', 'app_module', 'resource_addon', 'usage_pack')),
                title_ru            text    NOT NULL,
                licensing_mode      text    NOT NULL CHECK (licensing_mode IN (
                    'per_seat_subset', 'per_seat_standalone', 'account_flat', 'hybrid_base_plus_seats'
                )),
                seat_dependency     text    NOT NULL CHECK (seat_dependency IN (
                    'requires_base_seat', 'standalone_external_allowed', 'none'
                )),
                tax_category        text    NOT NULL DEFAULT 'ru_registry_software_license' CHECK (tax_category IN (
                    'ru_registry_software_license', 'taxable_standard_service', 'usage_metered_pool'
                )),
                revenue_recognition text    NOT NULL DEFAULT 'ratable_over_period' CHECK (revenue_recognition IN (
                    'ratable_over_period', 'upon_consumption'
                )),
                availability_status text    NOT NULL DEFAULT 'ga' CHECK (availability_status IN (
                    'ga', 'beta', 'reserved_seam', 'planned', 'deprecated'
                )),
                UNIQUE (catalog_version_id, slot_key),
                CONSTRAINT chk_cp_component_licensing_dependency CHECK (
                    (licensing_mode = 'per_seat_subset'        AND seat_dependency = 'requires_base_seat') OR
                    (licensing_mode = 'per_seat_standalone'    AND seat_dependency = 'standalone_external_allowed') OR
                    (licensing_mode = 'account_flat'           AND seat_dependency = 'none') OR
                    (licensing_mode = 'hybrid_base_plus_seats' AND seat_dependency IN ('requires_base_seat', 'standalone_external_allowed'))
                )
            );

            CREATE TABLE IF NOT EXISTS entitlements.cp_component_editions (
                id                  uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                component_id        uuid    NOT NULL REFERENCES entitlements.cp_catalog_components(id) ON DELETE RESTRICT,
                edition_code        text    NOT NULL CHECK (edition_code ~ '^[a-z0-9_]+$'),
                currency            char(3) NOT NULL DEFAULT 'RUB',
                billing_cycles      text[]  NOT NULL DEFAULT ARRAY['monthly', 'quarterly', 'annual'],
                flat_fee_minor      bigint  NOT NULL DEFAULT 0 CHECK (flat_fee_minor >= 0),
                tier_mode           text    NOT NULL CHECK (tier_mode IN ('graduated', 'flat_unit', 'volume', 'none')),
                min_qty             integer NOT NULL DEFAULT 1 CHECK (min_qty >= 0),
                max_qty             integer NULL CHECK (max_qty IS NULL OR max_qty >= min_qty),
                unit_step           integer NOT NULL DEFAULT 1 CHECK (unit_step >= 1),
                features_json       jsonb   NOT NULL DEFAULT '{}'::jsonb,
                limits_json         jsonb   NOT NULL DEFAULT '{}'::jsonb,
                trf_plan_version_id uuid    NULL,
                cmz_sku_id          uuid    NULL,
                UNIQUE (component_id, edition_code)
            );

            CREATE TABLE IF NOT EXISTS entitlements.cp_price_bands (
                id               uuid      PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                edition_id       uuid      NOT NULL REFERENCES entitlements.cp_component_editions(id) ON DELETE CASCADE,
                band_range       int4range NOT NULL,
                unit_price_minor bigint    NOT NULL CHECK (unit_price_minor >= 0),
                CONSTRAINT chk_cp_price_bands_lower_positive CHECK (pg_catalog.lower(band_range) >= 1),
                CONSTRAINT excl_cp_price_bands_non_overlapping EXCLUDE USING gist (edition_id WITH =, band_range WITH &&)
            );

            CREATE TABLE IF NOT EXISTS entitlements.cp_cycle_discounts (
                id                 uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                catalog_version_id uuid    NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE CASCADE,
                billing_cycle      text    NOT NULL CHECK (billing_cycle IN ('monthly', 'quarterly', 'annual')),
                months_multiplier  integer NOT NULL CHECK (months_multiplier IN (1, 3, 12)),
                discount_bps       integer NOT NULL DEFAULT 0 CHECK (discount_bps BETWEEN 0 AND 10000),
                UNIQUE (catalog_version_id, billing_cycle)
            );

            CREATE TABLE IF NOT EXISTS entitlements.cp_bundle_discounts (
                id                    uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                catalog_version_id    uuid    NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE CASCADE,
                bundle_code           text    NOT NULL,
                min_distinct_apps     integer NOT NULL CHECK (min_distinct_apps >= 2),
                eligible_slot_pattern text    NOT NULL DEFAULT '^app:',
                discount_bps          integer NOT NULL CHECK (discount_bps BETWEEN 1 AND 5000),
                priority              integer NOT NULL DEFAULT 100,
                UNIQUE (catalog_version_id, bundle_code)
            );

            CREATE TABLE IF NOT EXISTS entitlements.cp_feature_key_aliases (
                legacy_key    text PRIMARY KEY,
                canonical_key text NOT NULL CHECK (canonical_key ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.(enabled|limit|days)$'),
                deprecated_in text NOT NULL DEFAULT '2.0'
            );

            CREATE TABLE IF NOT EXISTS entitlements.cp_account_seat_pools (
                id                  uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id          uuid        NOT NULL,
                trf_space_id        uuid        NULL,
                slot_key            text        COLLATE "C" NOT NULL CHECK (slot_key ~ '^(plan:base|app:[a-z][a-z0-9_]{1,47})$'),
                edition_code        text        NOT NULL DEFAULT 'standard',
                licensing_mode      text        NOT NULL CHECK (licensing_mode IN (
                    'per_seat_subset', 'per_seat_standalone', 'account_flat', 'hybrid_base_plus_seats'
                )),
                seat_dependency     text        NOT NULL CHECK (seat_dependency IN (
                    'requires_base_seat', 'standalone_external_allowed', 'none'
                )),
                purchased_seats     integer     NOT NULL CHECK (purchased_seats >= 0),
                min_committed_seats integer     NOT NULL DEFAULT 0 CHECK (min_committed_seats >= 0),
                assigned_seats      integer     NOT NULL DEFAULT 0 CHECK (assigned_seats >= 0),
                grace_excess_seats  integer     NOT NULL DEFAULT 0 CHECK (grace_excess_seats >= 0),
                pool_state          text        COLLATE "C" NOT NULL DEFAULT 'active' CHECK (pool_state IN (
                    'active', 'grace_over_quota', 'over_quota_enforced', 'suspended_unpaid'
                )),
                grace_started_at    timestamptz NULL,
                grace_ends_at       timestamptz NULL,
                pool_epoch          bigint      NOT NULL DEFAULT 1 CHECK (pool_epoch >= 1),
                updated_at          timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (account_id, slot_key),
                CONSTRAINT chk_cp_pool_capacity_invariant CHECK (
                    assigned_seats <= purchased_seats + grace_excess_seats
                ),
                CONSTRAINT chk_cp_grace_excess_only_in_over_quota CHECK (
                    grace_excess_seats = 0 OR pool_state IN ('grace_over_quota', 'over_quota_enforced')
                )
            );
            CREATE INDEX IF NOT EXISTS idx_cp_account_seat_pools_account
                ON entitlements.cp_account_seat_pools (account_id, slot_key);
            CREATE INDEX IF NOT EXISTS idx_cp_account_seat_pools_grace_due
                ON entitlements.cp_account_seat_pools (grace_ends_at)
                WHERE pool_state = 'grace_over_quota';

            CREATE OR REPLACE FUNCTION entitlements.enforce_subset_base_seat_cap()
            RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, entitlements, pg_temp
            AS $$
            DECLARE
                v_base_purchased integer;
                v_max_app_subset integer;
            BEGIN
                IF NEW.assigned_seats < 0 OR NEW.assigned_seats > (NEW.purchased_seats + NEW.grace_excess_seats) THEN
                    RAISE EXCEPTION 'seat_pool_capacity_violation: assigned=% > purchased(%) + grace(%)',
                        NEW.assigned_seats, NEW.purchased_seats, NEW.grace_excess_seats
                        USING ERRCODE = '23514';
                END IF;

                IF NEW.slot_key = 'plan:base' THEN
                    SELECT COALESCE(MAX(purchased_seats), 0)
                      INTO v_max_app_subset
                      FROM entitlements.cp_account_seat_pools
                     WHERE account_id = NEW.account_id
                       AND slot_key <> 'plan:base'
                       AND seat_dependency = 'requires_base_seat'
                       AND pool_state = 'active';

                    IF NEW.pool_state = 'active' AND NEW.purchased_seats < v_max_app_subset THEN
                        RAISE EXCEPTION 'base_seats_below_subset_app_pool: base=% < max_subset_app=%',
                            NEW.purchased_seats, v_max_app_subset
                            USING ERRCODE = '23514';
                    END IF;
                ELSIF NEW.seat_dependency = 'requires_base_seat' AND NEW.pool_state = 'active' THEN
                    SELECT purchased_seats
                      INTO v_base_purchased
                      FROM entitlements.cp_account_seat_pools
                     WHERE account_id = NEW.account_id
                       AND slot_key = 'plan:base';

                    IF v_base_purchased IS NULL OR NEW.purchased_seats > v_base_purchased THEN
                        RAISE EXCEPTION 'subset_app_exceeds_base_seats: slot=% app=% > base=%',
                            NEW.slot_key, NEW.purchased_seats, COALESCE(v_base_purchased, 0)
                            USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION entitlements.enforce_subset_base_seat_cap() FROM PUBLIC;

            DROP TRIGGER IF EXISTS trg_enforce_subset_base_seat_cap ON entitlements.cp_account_seat_pools;
            CREATE TRIGGER trg_enforce_subset_base_seat_cap
                BEFORE INSERT OR UPDATE ON entitlements.cp_account_seat_pools
                FOR EACH ROW EXECUTE FUNCTION entitlements.enforce_subset_base_seat_cap();

            CREATE TABLE IF NOT EXISTS entitlements.cp_seat_allocations (
                id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                pool_id          uuid        NOT NULL REFERENCES entitlements.cp_account_seat_pools(id) ON DELETE RESTRICT,
                account_id       uuid        NOT NULL,
                slot_key         text        COLLATE "C" NOT NULL CHECK (slot_key ~ '^(plan:base|app:[a-z][a-z0-9_]{1,47})$'),
                user_id          uuid        NOT NULL,
                seat_ordinal     integer     NOT NULL CHECK (seat_ordinal >= 1),
                state            text        COLLATE "C" NOT NULL CHECK (state IN (
                    'reserved_lease', 'active', 'read_only_excess', 'released'
                )),
                is_pinned        boolean     NOT NULL DEFAULT false,
                pool_epoch       bigint      NOT NULL DEFAULT 1 CHECK (pool_epoch >= 1),
                custody_proof    bytea       NOT NULL CHECK (pg_catalog.octet_length(custody_proof) = 64),
                signing_kid      text        COLLATE "C" NOT NULL,
                idempotency_key  text        NOT NULL CHECK (pg_catalog.length(idempotency_key) BETWEEN 1 AND 160),
                lease_expires_at timestamptz NULL,
                assigned_by      uuid        NOT NULL,
                released_at      timestamptz NULL,
                release_reason   text        NULL,
                created_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at       timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (account_id, idempotency_key),
                CONSTRAINT chk_cp_seat_release_timestamp CHECK ((state = 'released') = (released_at IS NOT NULL))
            );
            CREATE UNIQUE INDEX IF NOT EXISTS uq_cp_seat_pool_ordinal
                ON entitlements.cp_seat_allocations (pool_id, seat_ordinal)
                WHERE state IN ('reserved_lease', 'active', 'read_only_excess');
            CREATE UNIQUE INDEX IF NOT EXISTS uq_cp_seat_pool_user
                ON entitlements.cp_seat_allocations (pool_id, user_id)
                WHERE state IN ('reserved_lease', 'active', 'read_only_excess');
            CREATE INDEX IF NOT EXISTS idx_cp_seat_lease_sweeper
                ON entitlements.cp_seat_allocations (lease_expires_at)
                WHERE state = 'reserved_lease';
            CREATE INDEX IF NOT EXISTS idx_cp_seat_grace_rank
                ON entitlements.cp_seat_allocations (pool_id, is_pinned DESC, seat_ordinal ASC, id ASC)
                WHERE state IN ('active', 'read_only_excess');
            SQL);

        $this->applyRlsPolicies($db);
    }

    public function downControlPlane(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_enforce_subset_base_seat_cap ON entitlements.cp_account_seat_pools;
            DROP FUNCTION IF EXISTS entitlements.enforce_subset_base_seat_cap();
            DROP TABLE IF EXISTS entitlements.cp_seat_allocations;
            DROP TABLE IF EXISTS entitlements.cp_account_seat_pools;
            DROP TABLE IF EXISTS entitlements.cp_feature_key_aliases;
            DROP TABLE IF EXISTS entitlements.cp_bundle_discounts;
            DROP TABLE IF EXISTS entitlements.cp_cycle_discounts;
            DROP TABLE IF EXISTS entitlements.cp_price_bands;
            DROP TABLE IF EXISTS entitlements.cp_component_editions;
            DROP TABLE IF EXISTS entitlements.cp_catalog_components;
            DROP TABLE IF EXISTS entitlements.cp_catalog_versions;
            SQL);
    }

    private function applyRlsPolicies(ConnectionInterface $db): void
    {
        $rls = new RlsPolicyBuilder($db, 'entitlements');

        foreach (['cp_account_seat_pools', 'cp_seat_allocations'] as $table) {
            $rls->forTable($table)
                ->forRuntimeRoles(['cp_runtime', 'cp_worker'])
                ->withMaintenanceRole('cp_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->accountScoped('account_id', 'flexcrm.account_id')
                ->applyToTable();
        }

        $catalogReadPredicate = "((SELECT current_user) IN ('cp_runtime', 'cp_worker'))";
        $catalogWritePredicate = "((SELECT current_user) = 'cp_worker')";
        foreach ([
            'cp_catalog_versions',
            'cp_catalog_components',
            'cp_component_editions',
            'cp_price_bands',
            'cp_cycle_discounts',
            'cp_bundle_discounts',
            'cp_feature_key_aliases',
        ] as $catalogTable) {
            $rls->forTable($catalogTable)
                ->forRuntimeRoles(['cp_runtime', 'cp_worker'])
                ->withMaintenanceRole('cp_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->readOnlyForRuntime(['cp_worker'], allowDelete: true)
                ->withCustomPredicates(
                    select: $catalogReadPredicate,
                    insert: $catalogWritePredicate,
                    updateUsing: $catalogWritePredicate,
                    updateCheck: $catalogWritePredicate,
                    delete: $catalogWritePredicate,
                )
                ->applyToTable();
        }
    }
};
