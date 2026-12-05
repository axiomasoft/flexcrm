<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E9.3 — Offline SchemaSet `vert-hospitality` (8 `htl_*` tables in `vert_hospitality`):
 * - Native PostgreSQL 19 temporal `PRIMARY KEY (company_id, room_type_id, rate_plan_id, valid_period WITHOUT OVERLAPS)` on `htl_seasonal_rates`
 * - Partial GiST exclusion `CONSTRAINT ex_htl_reservations_no_room_overlap` on `htl_reservations`
 * - Strictly 0 cross-schema FKs, 0 floating-point or legacy currency columns, 0 runtime DDL.
 */
return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'vert_hospitality';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ext;

            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_extension WHERE extname = 'btree_gist') THEN
                    CREATE EXTENSION IF NOT EXISTS btree_gist SCHEMA ext;
                END IF;
            END $$;

            CREATE SCHEMA IF NOT EXISTS vert_hospitality AUTHORIZATION crm_core_owner;

            SET LOCAL search_path = pg_catalog, vert_hospitality, ext, public, pg_temp;

            CREATE TABLE IF NOT EXISTS vert_hospitality.htl_properties (
                id              uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id      uuid NOT NULL,
                company_id      uuid NOT NULL,
                code            text COLLATE "C" NOT NULL,
                name            text NOT NULL,
                timezone        text COLLATE "C" NOT NULL DEFAULT 'Europe/Moscow',
                checkin_time    time NOT NULL DEFAULT '14:00:00',
                checkout_time   time NOT NULL DEFAULT '12:00:00',
                currency        char(3) NOT NULL DEFAULT 'RUB',
                UNIQUE (account_id, company_id, code)
            );

            CREATE TABLE IF NOT EXISTS vert_hospitality.htl_room_types (
                id              uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id      uuid NOT NULL,
                company_id      uuid NOT NULL,
                property_id     uuid NOT NULL REFERENCES vert_hospitality.htl_properties(id) ON DELETE RESTRICT,
                code            text COLLATE "C" NOT NULL,
                name            text NOT NULL,
                base_occupancy  smallint NOT NULL CHECK (base_occupancy >= 1),
                max_occupancy   smallint NOT NULL CHECK (max_occupancy >= base_occupancy),
                UNIQUE (property_id, code)
            );

            CREATE TABLE IF NOT EXISTS vert_hospitality.htl_rooms (
                id                  uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id          uuid NOT NULL,
                company_id          uuid NOT NULL,
                property_id         uuid NOT NULL REFERENCES vert_hospitality.htl_properties(id) ON DELETE RESTRICT,
                room_type_id        uuid NOT NULL REFERENCES vert_hospitality.htl_room_types(id) ON DELETE RESTRICT,
                room_number         text COLLATE "C" NOT NULL,
                floor_label         text COLLATE "C",
                housekeeping_status text COLLATE "C" NOT NULL DEFAULT 'clean'
                    CHECK (housekeeping_status IN ('clean', 'dirty', 'inspected', 'out_of_order')),
                UNIQUE (property_id, room_number)
            );

            CREATE TABLE IF NOT EXISTS vert_hospitality.htl_rate_plans (
                id                uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id        uuid NOT NULL,
                company_id        uuid NOT NULL,
                property_id       uuid NOT NULL REFERENCES vert_hospitality.htl_properties(id) ON DELETE RESTRICT,
                code              text COLLATE "C" NOT NULL,
                name              text NOT NULL,
                meal_plan         text COLLATE "C" NOT NULL DEFAULT 'ro'
                    CHECK (meal_plan IN ('ro', 'bb', 'hb', 'fb', 'ai')),
                cancellation_kind text COLLATE "C" NOT NULL DEFAULT 'flexible'
                    CHECK (cancellation_kind IN ('flexible', 'non_refundable')),
                vat_rate_code     text COLLATE "C" NOT NULL DEFAULT 'vat_0',
                UNIQUE (property_id, code)
            );

            CREATE TABLE IF NOT EXISTS vert_hospitality.htl_seasonal_rates (
                account_id              uuid NOT NULL,
                company_id              uuid NOT NULL,
                room_type_id            uuid NOT NULL REFERENCES vert_hospitality.htl_room_types(id) ON DELETE RESTRICT,
                rate_plan_id            uuid NOT NULL REFERENCES vert_hospitality.htl_rate_plans(id) ON DELETE RESTRICT,
                valid_period            daterange NOT NULL
                    CHECK (NOT pg_catalog.isempty(valid_period) AND pg_catalog.lower_inc(valid_period) AND NOT pg_catalog.upper_inc(valid_period)),
                nightly_rate_minor      bigint NOT NULL CHECK (nightly_rate_minor >= 0),
                extra_guest_rate_minor  bigint NOT NULL DEFAULT 0 CHECK (extra_guest_rate_minor >= 0),
                min_stay_nights         smallint NOT NULL DEFAULT 1 CHECK (min_stay_nights >= 1),
                currency                char(3) NOT NULL DEFAULT 'RUB',
                PRIMARY KEY (company_id, room_type_id, rate_plan_id, valid_period WITHOUT OVERLAPS)
            );

            CREATE TABLE IF NOT EXISTS vert_hospitality.htl_reservations (
                id                  uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id          uuid NOT NULL,
                company_id          uuid NOT NULL,
                property_id         uuid NOT NULL REFERENCES vert_hospitality.htl_properties(id) ON DELETE RESTRICT,
                room_type_id        uuid NOT NULL REFERENCES vert_hospitality.htl_room_types(id) ON DELETE RESTRICT,
                room_id             uuid REFERENCES vert_hospitality.htl_rooms(id) ON DELETE RESTRICT,
                rate_plan_id        uuid NOT NULL REFERENCES vert_hospitality.htl_rate_plans(id) ON DELETE RESTRICT,
                booking_code        text COLLATE "C" NOT NULL,
                stay_period         daterange NOT NULL
                    CHECK (NOT pg_catalog.isempty(stay_period) AND pg_catalog.lower_inc(stay_period) AND NOT pg_catalog.upper_inc(stay_period)),
                status              text COLLATE "C" NOT NULL DEFAULT 'confirmed'
                    CHECK (status IN ('hold', 'confirmed', 'checked_in', 'checked_out', 'cancelled', 'no_show', 'voided')),
                guest_contact_id    uuid NOT NULL,
                payer_company_id    uuid,
                adults_count        smallint NOT NULL CHECK (adults_count >= 1),
                children_count      smallint NOT NULL DEFAULT 0 CHECK (children_count >= 0),
                quoted_total_minor  bigint NOT NULL CHECK (quoted_total_minor >= 0),
                currency            char(3) NOT NULL DEFAULT 'RUB',
                ota_channel_code    text COLLATE "C",
                ota_external_id     text COLLATE "C",
                created_by          uuid NOT NULL,
                created_at          timestamptz NOT NULL DEFAULT pg_catalog.now(),
                updated_at          timestamptz NOT NULL DEFAULT pg_catalog.now(),
                UNIQUE (account_id, company_id, booking_code),
                CONSTRAINT ex_htl_reservations_no_room_overlap
                    EXCLUDE USING gist (
                        company_id WITH =,
                        room_id WITH =,
                        stay_period WITH &&
                    )
                    WHERE (room_id IS NOT NULL AND status NOT IN ('cancelled', 'no_show', 'voided'))
            );

            CREATE INDEX IF NOT EXISTS idx_htl_reservations_chessboard
                ON vert_hospitality.htl_reservations (account_id, company_id, property_id, status)
                INCLUDE (room_id, room_type_id, stay_period);

            CREATE TABLE IF NOT EXISTS vert_hospitality.htl_folios (
                id                      uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id              uuid NOT NULL,
                company_id              uuid NOT NULL,
                reservation_id          uuid NOT NULL REFERENCES vert_hospitality.htl_reservations(id) ON DELETE RESTRICT,
                folio_number            text COLLATE "C" NOT NULL,
                status                  text COLLATE "C" NOT NULL DEFAULT 'open'
                    CHECK (status IN ('open', 'closed', 'voided')),
                total_net_minor         bigint NOT NULL DEFAULT 0,
                total_vat_minor         bigint NOT NULL DEFAULT 0,
                total_gross_minor       bigint NOT NULL DEFAULT 0 CHECK (total_gross_minor = total_net_minor + total_vat_minor),
                paid_minor              bigint NOT NULL DEFAULT 0,
                currency                char(3) NOT NULL DEFAULT 'RUB',
                finance_operation_id    uuid,
                closed_at               timestamptz,
                created_at              timestamptz NOT NULL DEFAULT pg_catalog.now(),
                UNIQUE (account_id, company_id, folio_number)
            );

            CREATE TABLE IF NOT EXISTS vert_hospitality.htl_folio_charges (
                id                   uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id           uuid NOT NULL,
                company_id           uuid NOT NULL,
                folio_id             uuid NOT NULL REFERENCES vert_hospitality.htl_folios(id) ON DELETE RESTRICT,
                charge_date          date NOT NULL,
                service_code         text COLLATE "C" NOT NULL,
                description          text NOT NULL,
                quantity             numeric(18,6) NOT NULL DEFAULT 1.000000,
                unit_price_net_minor bigint NOT NULL,
                net_minor            bigint NOT NULL,
                vat_rate_code        text COLLATE "C" NOT NULL,
                vat_minor            bigint NOT NULL,
                gross_minor          bigint NOT NULL CHECK (gross_minor = net_minor + vat_minor),
                created_by           uuid NOT NULL,
                created_at           timestamptz NOT NULL DEFAULT pg_catalog.now()
            );

            CREATE INDEX IF NOT EXISTS idx_htl_folio_charges_folio_lines
                ON vert_hospitality.htl_folio_charges (company_id, folio_id, charge_date, created_at, id);
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS vert_hospitality.htl_folio_charges;
            DROP TABLE IF EXISTS vert_hospitality.htl_folios;
            DROP TABLE IF EXISTS vert_hospitality.htl_reservations;
            DROP TABLE IF EXISTS vert_hospitality.htl_seasonal_rates;
            DROP TABLE IF EXISTS vert_hospitality.htl_rate_plans;
            DROP TABLE IF EXISTS vert_hospitality.htl_rooms;
            DROP TABLE IF EXISTS vert_hospitality.htl_room_types;
            DROP TABLE IF EXISTS vert_hospitality.htl_properties;
            SQL);
    }
};
