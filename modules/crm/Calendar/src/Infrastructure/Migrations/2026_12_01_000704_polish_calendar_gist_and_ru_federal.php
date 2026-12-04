<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg\PgWorkCalendarRepository;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    private const array COMPANY_SCOPED_TABLES = [
        'calendars',
        'calendar_shares',
        'events',
        'resources',
        'resource_bookings',
        'sync_changelog',
        'work_calendars',
        'work_calendar_exceptions',
    ];

    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'contract';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'calendar';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS calendar AUTHORIZATION crm_core_owner;
            CREATE SCHEMA IF NOT EXISTS ext;

            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_extension WHERE extname = 'btree_gist') THEN
                    CREATE EXTENSION IF NOT EXISTS btree_gist SCHEMA ext;
                END IF;
            END $$;

            SET LOCAL search_path = pg_catalog, calendar, ext, pg_temp;

            CREATE TABLE IF NOT EXISTS calendar.calendars (
                id                  uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id          uuid        NOT NULL,
                kind                text        NOT NULL CHECK (kind IN ('personal', 'group', 'company', 'resource')),
                name                text        NOT NULL,
                owner_user_id       uuid        NULL,
                group_id            uuid        NULL,
                is_default          boolean     NOT NULL DEFAULT false,
                caldav_uri          text        NOT NULL CHECK (caldav_uri ~ '^[A-Za-z0-9_-]{1,128}$'),
                sync_token_seq      bigint      NOT NULL DEFAULT 1 CHECK (sync_token_seq >= 1),
                ctag                bigint      NOT NULL DEFAULT 1,
                company_default_acl text        NOT NULL DEFAULT 'none' CHECK (company_default_acl IN ('none', 'view_busy', 'view', 'edit')),
                created_at          timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, caldav_uri)
            );

            CREATE TABLE IF NOT EXISTS calendar.calendar_shares (
                id           uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id   uuid        NOT NULL,
                calendar_id  uuid        NOT NULL REFERENCES calendar.calendars(id) ON DELETE CASCADE,
                grantee_type text        NOT NULL CHECK (grantee_type IN ('user', 'department', 'group')),
                grantee_id   uuid        NOT NULL,
                access_level text        NOT NULL CHECK (access_level IN ('view_busy', 'view', 'edit')),
                access_rank  smallint    GENERATED ALWAYS AS ((CASE access_level WHEN 'view_busy' THEN 10 WHEN 'view' THEN 20 WHEN 'edit' THEN 30 END)::smallint) STORED,
                created_at   timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (calendar_id, grantee_type, grantee_id)
            );

            CREATE TABLE IF NOT EXISTS calendar.events (
                id                   uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id           uuid        NOT NULL,
                calendar_id          uuid        NOT NULL REFERENCES calendar.calendars(id) ON DELETE CASCADE,
                ical_uid             text        NOT NULL,
                title                text        NOT NULL DEFAULT '',
                description          text        NULL,
                starts_at_utc        timestamptz NOT NULL,
                ends_at_utc          timestamptz NOT NULL,
                timezone             text        NOT NULL DEFAULT 'Europe/Moscow',
                status               text        NOT NULL DEFAULT 'confirmed' CHECK (status IN ('tentative', 'confirmed', 'cancelled')),
                transparency         text        NOT NULL DEFAULT 'opaque' CHECK (transparency IN ('opaque', 'transparent')),
                visibility           text        NOT NULL DEFAULT 'default' CHECK (visibility IN ('default', 'public', 'private', 'confidential')),
                rrule                text        NULL,
                ical_sequence        integer     NOT NULL DEFAULT 0 CHECK (ical_sequence >= 0),
                origin_mutation_hash varchar(96) NULL,
                subject_ref          text        NULL CHECK (subject_ref IS NULL OR subject_ref ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*:[0-9a-fA-F-]{36}$'),
                attendees_json       jsonb       NOT NULL DEFAULT '[]'::jsonb,
                valarm_offsets_json  jsonb       NOT NULL DEFAULT '[]'::jsonb,
                version              bigint      NOT NULL DEFAULT 1,
                created_at           timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at           timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CHECK (starts_at_utc < ends_at_utc),
                UNIQUE (calendar_id, ical_uid)
            );
            ALTER TABLE calendar.events ADD COLUMN IF NOT EXISTS starts_at_utc timestamptz NULL;
            ALTER TABLE calendar.events ADD COLUMN IF NOT EXISTS ends_at_utc timestamptz NULL;
            ALTER TABLE calendar.events ADD COLUMN IF NOT EXISTS ical_sequence integer NOT NULL DEFAULT 0;
            ALTER TABLE calendar.events ADD COLUMN IF NOT EXISTS origin_mutation_hash varchar(96) NULL;
            ALTER TABLE calendar.events ADD COLUMN IF NOT EXISTS subject_ref text NULL;
            ALTER TABLE calendar.events ADD COLUMN IF NOT EXISTS attendees_json jsonb NOT NULL DEFAULT '[]'::jsonb;
            ALTER TABLE calendar.events ADD COLUMN IF NOT EXISTS valarm_offsets_json jsonb NOT NULL DEFAULT '[]'::jsonb;
            ALTER TABLE calendar.events ADD COLUMN IF NOT EXISTS version bigint NOT NULL DEFAULT 1;
            DO $$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM pg_catalog.pg_attribute
                    WHERE attrelid = 'calendar.events'::regclass AND attname = 'dtstart_utc' AND NOT attisdropped
                ) THEN
                    UPDATE calendar.events
                    SET starts_at_utc = COALESCE(starts_at_utc, dtstart_utc),
                        ends_at_utc = COALESCE(ends_at_utc, dtstart_utc + pg_catalog.make_interval(secs => COALESCE(duration_seconds, 1800)))
                    WHERE starts_at_utc IS NULL OR ends_at_utc IS NULL;
                END IF;
                IF EXISTS (
                    SELECT 1 FROM pg_catalog.pg_attribute
                    WHERE attrelid = 'calendar.events'::regclass AND attname = 'dtstart_local' AND attnotnull AND NOT attisdropped
                ) THEN
                    ALTER TABLE calendar.events ALTER COLUMN dtstart_local DROP NOT NULL;
                END IF;
                IF EXISTS (
                    SELECT 1 FROM pg_catalog.pg_attribute
                    WHERE attrelid = 'calendar.events'::regclass AND attname = 'dtstart_utc' AND attnotnull AND NOT attisdropped
                ) THEN
                    ALTER TABLE calendar.events ALTER COLUMN dtstart_utc DROP NOT NULL;
                END IF;
                IF EXISTS (
                    SELECT 1 FROM pg_catalog.pg_attribute
                    WHERE attrelid = 'calendar.events'::regclass AND attname = 'duration_seconds' AND attnotnull AND NOT attisdropped
                ) THEN
                    ALTER TABLE calendar.events ALTER COLUMN duration_seconds DROP NOT NULL;
                END IF;
                IF EXISTS (
                    SELECT 1 FROM pg_catalog.pg_attribute
                    WHERE attrelid = 'calendar.events'::regclass AND attname = 'tzdata_version' AND attnotnull AND NOT attisdropped
                ) THEN
                    ALTER TABLE calendar.events ALTER COLUMN tzdata_version DROP NOT NULL;
                END IF;
            END $$;
            CREATE INDEX IF NOT EXISTS idx_calendar_events_range ON calendar.events (company_id, calendar_id, starts_at_utc, ends_at_utc);

            CREATE TABLE IF NOT EXISTS calendar.resources (
                id                  uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id          uuid        NOT NULL,
                calendar_id         uuid        NOT NULL REFERENCES calendar.calendars(id) ON DELETE RESTRICT,
                kind                text        NOT NULL CHECK (kind IN ('meeting_room', 'equipment', 'vehicle')),
                code                text        NOT NULL,
                title               text        NOT NULL DEFAULT '',
                capacity            integer     NOT NULL DEFAULT 1 CHECK (capacity > 0),
                booking_window_days integer     NOT NULL DEFAULT 180 CHECK (booking_window_days BETWEEN 1 AND 365),
                UNIQUE (company_id, code)
            );
            ALTER TABLE calendar.resources ADD COLUMN IF NOT EXISTS title text NOT NULL DEFAULT '';

            CREATE TABLE IF NOT EXISTS calendar.resource_bookings (
                id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id        uuid        NOT NULL,
                resource_id       uuid        NOT NULL REFERENCES calendar.resources(id) ON DELETE RESTRICT,
                event_id          uuid        NOT NULL,
                booked_by_user_id uuid        NOT NULL,
                slot              tstzrange   NOT NULL CHECK (NOT isempty(slot) AND lower_inc(slot) AND NOT upper_inc(slot)),
                status            text        NOT NULL DEFAULT 'confirmed' CHECK (status IN ('tentative', 'confirmed', 'cancelled')),
                created_at        timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CONSTRAINT ex_calendar_resource_no_overlap
                    EXCLUDE USING gist (company_id ext.gist_uuid_ops WITH =, resource_id ext.gist_uuid_ops WITH =, slot WITH &&)
                    WHERE (status = 'confirmed')
            );
            ALTER TABLE calendar.resource_bookings ADD COLUMN IF NOT EXISTS booked_by_user_id uuid NULL;
            DO $$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM pg_catalog.pg_attribute
                    WHERE attrelid = 'calendar.resource_bookings'::regclass AND attname = 'booked_by' AND NOT attisdropped
                ) THEN
                    UPDATE calendar.resource_bookings
                    SET booked_by_user_id = COALESCE(booked_by_user_id, booked_by)
                    WHERE booked_by_user_id IS NULL;
                    ALTER TABLE calendar.resource_bookings ALTER COLUMN booked_by DROP NOT NULL;
                END IF;
                IF EXISTS (
                    SELECT 1 FROM pg_catalog.pg_attribute
                    WHERE attrelid = 'calendar.resource_bookings'::regclass AND attname = 'idempotency_key' AND attnotnull AND NOT attisdropped
                ) THEN
                    ALTER TABLE calendar.resource_bookings ALTER COLUMN idempotency_key DROP NOT NULL;
                END IF;
                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint WHERE conname = 'ex_calendar_resource_no_overlap'
                ) THEN
                    ALTER TABLE calendar.resource_bookings
                        ADD CONSTRAINT ex_calendar_resource_no_overlap
                        EXCLUDE USING gist (company_id ext.gist_uuid_ops WITH =, resource_id ext.gist_uuid_ops WITH =, slot WITH &&)
                        WHERE (status = 'confirmed');
                END IF;
            END $$;

            CREATE TABLE IF NOT EXISTS calendar.sync_changelog (
                id             uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id     uuid        NOT NULL,
                calendar_id    uuid        NOT NULL REFERENCES calendar.calendars(id) ON DELETE CASCADE,
                sync_token_seq bigint      NOT NULL CHECK (sync_token_seq >= 1),
                object_uri     text        NOT NULL,
                change_kind    text        NOT NULL CHECK (change_kind IN ('added', 'modified', 'deleted')),
                quoted_etag    text        NOT NULL CHECK (quoted_etag ~ '^".+"$'),
                created_at     timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (calendar_id, sync_token_seq)
            );

            CREATE TABLE IF NOT EXISTS calendar.work_calendars (
                id                    uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id            uuid    NOT NULL,
                calendar_code         text    NOT NULL CHECK (calendar_code ~ '^[A-Z0-9_-]{2,32}$'),
                title                 text    NOT NULL,
                standard_week_minutes integer NOT NULL DEFAULT 2400 CHECK (standard_week_minutes > 0),
                timezone              text    NOT NULL DEFAULT 'Europe/Moscow',
                UNIQUE (company_id, calendar_code)
            );

            CREATE TABLE IF NOT EXISTS calendar.work_calendar_exceptions (
                calendar_id  uuid    NOT NULL REFERENCES calendar.work_calendars(id) ON DELETE CASCADE,
                company_id   uuid    NOT NULL,
                exception_on date    NOT NULL,
                day_kind     text    NOT NULL CHECK (day_kind IN ('holiday', 'weekend_transfer_workday', 'shortened_preholiday', 'regional_holiday')),
                work_minutes integer NOT NULL CHECK (work_minutes BETWEEN 0 AND 1440),
                PRIMARY KEY (calendar_id, exception_on)
            );
            SQL);

        foreach (self::COMPANY_SCOPED_TABLES as $table) {
            foreach (['select', 'insert', 'update', 'delete', 'system'] as $suffix) {
                $db->statement(sprintf('DROP POLICY IF EXISTS "p_%s_%s" ON "calendar"."%s"', $table, $suffix, $table));
                $db->statement(sprintf('DROP POLICY IF EXISTS "%s_%s" ON "calendar"."%s"', $table, $suffix, $table));
            }
            $db->statement(sprintf('DROP POLICY IF EXISTS "%s_maint" ON "calendar"."%s"', $table, $table));

            $rls->forTable($table)
                ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
                ->withMaintenanceRole('crm_core_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->companyScoped(
                    scopeColumn: 'company_id',
                    activeScopeGuc: 'flexcrm.active_company_id',
                    visibleScopesGuc: 'flexcrm.visible_company_ids',
                    modeGuc: 'flexcrm.company_mode',
                    activeScopeFallbackGuc: 'flexcrm.company_id',
                )
                ->applyToTable();
        }

        // Idempotent RU_FEDERAL 2026 seed (247 working, 118 weekend/holiday, 4 shortened pre-holiday -1h = 1972h)
        $activeCompany = $db->scalar("SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')", [], false);
        if (! is_string($activeCompany) || $activeCompany === '') {
            $activeCompany = $db->scalar("SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')", [], false);
        }
        if (is_string($activeCompany) && $activeCompany !== '') {
            $calendarId = '0194f3a0-0000-7000-8000-000000002026';
            $db->statement(
                "INSERT INTO calendar.work_calendars (id, company_id, calendar_code, title, standard_week_minutes, timezone)
                 VALUES (?::uuid, ?::uuid, 'RU_FEDERAL', 'Производственный календарь РФ 2026', 2400, 'Europe/Moscow')
                 ON CONFLICT (company_id, calendar_code) DO NOTHING",
                [$calendarId, $activeCompany],
            );

            $resolvedId = (string) $db->scalar(
                "SELECT id::text FROM calendar.work_calendars WHERE company_id = ?::uuid AND calendar_code = 'RU_FEDERAL' LIMIT 1",
                [$activeCompany],
            );

            $exceptions = PgWorkCalendarRepository::buildRuFederalExceptionsForRange(
                companyId: $activeCompany,
                calendarId: $resolvedId,
                fromDate: new DateTimeImmutable('2026-01-01', new DateTimeZone('UTC')),
                toDate: new DateTimeImmutable('2026-12-31', new DateTimeZone('UTC')),
            );

            foreach ($exceptions as $exc) {
                $db->statement(
                    'INSERT INTO calendar.work_calendar_exceptions (calendar_id, company_id, exception_on, day_kind, work_minutes)
                     VALUES (?::uuid, ?::uuid, ?::date, ?, ?)
                     ON CONFLICT (calendar_id, exception_on) DO NOTHING',
                    [
                        $resolvedId,
                        $activeCompany,
                        $exc->exceptionOn->format('Y-m-d'),
                        $exc->dayKind,
                        $exc->workMinutes,
                    ],
                );
            }
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS calendar.work_calendar_exceptions;
            DROP TABLE IF EXISTS calendar.work_calendars;
            DROP TABLE IF EXISTS calendar.sync_changelog;
            DROP TABLE IF EXISTS calendar.resource_bookings;
            DROP TABLE IF EXISTS calendar.resources;
            DROP TABLE IF EXISTS calendar.events;
            DROP TABLE IF EXISTS calendar.calendars;
            SQL);
    }
};
