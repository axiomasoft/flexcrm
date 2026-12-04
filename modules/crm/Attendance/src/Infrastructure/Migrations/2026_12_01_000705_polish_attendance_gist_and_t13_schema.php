<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    private const array COMPANY_SCOPED_TABLES = [
        'work_schedules',
        'employee_schedule_assignments',
        'absence_requests',
        'day_overrides',
        'timesheet_periods',
        'timesheet_rows',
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
        return 'attendance';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS attendance AUTHORIZATION crm_core_owner;
            CREATE SCHEMA IF NOT EXISTS ext;

            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_extension WHERE extname = 'btree_gist') THEN
                    CREATE EXTENSION IF NOT EXISTS btree_gist SCHEMA ext;
                END IF;
            END $$;

            SET LOCAL search_path = pg_catalog, attendance, ext, pg_temp;

            -- Calendar module (Depth 3) is the sole owner of RF production calendars (ADR-N15, CF-18)
            DROP TABLE IF EXISTS attendance.production_calendars CASCADE;
            DROP TABLE IF EXISTS attendance.att_production_calendars CASCADE;
            DROP TABLE IF EXISTS attendance.att_production_calendar_days CASCADE;
            DROP TABLE IF EXISTS attendance.att_production_calendar_years CASCADE;
            DROP TABLE IF EXISTS attendance.work_calendar_exceptions CASCADE;

            CREATE TABLE IF NOT EXISTS attendance.work_schedules (
                id               uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id       uuid    NOT NULL,
                work_calendar_id uuid    NOT NULL DEFAULT '0194f3a0-0000-7000-8000-000000002026'::uuid, -- Opaque ref to calendar.work_calendars(id)
                title            text    NOT NULL DEFAULT '',
                weekly_minutes   integer NOT NULL DEFAULT 2400 CHECK (weekly_minutes BETWEEN 60 AND 3600),
                pattern_json     jsonb   NOT NULL DEFAULT '{}'::jsonb
            );
            ALTER TABLE attendance.work_schedules ADD COLUMN IF NOT EXISTS work_calendar_id uuid NOT NULL DEFAULT '0194f3a0-0000-7000-8000-000000002026'::uuid;
            ALTER TABLE attendance.work_schedules ADD COLUMN IF NOT EXISTS title text NOT NULL DEFAULT '';
            ALTER TABLE attendance.work_schedules ADD COLUMN IF NOT EXISTS weekly_minutes integer NOT NULL DEFAULT 2400;
            ALTER TABLE attendance.work_schedules ADD COLUMN IF NOT EXISTS pattern_json jsonb NOT NULL DEFAULT '{}'::jsonb;
            DO $$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM pg_catalog.pg_attribute
                    WHERE attrelid = 'attendance.work_schedules'::regclass AND attname = 'name' AND NOT attisdropped
                ) THEN
                    UPDATE attendance.work_schedules
                    SET title = COALESCE(NULLIF(title, ''), name),
                        weekly_minutes = COALESCE(weekly_minutes, weekly_norm_minutes, 2400)
                    WHERE title = '';
                END IF;
            END $$;

            CREATE TABLE IF NOT EXISTS attendance.employee_schedule_assignments (
                id                 uuid      PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id         uuid      NOT NULL,
                employee_member_id uuid      NOT NULL,
                schedule_id        uuid      NOT NULL REFERENCES attendance.work_schedules(id) ON DELETE RESTRICT,
                effective_period   daterange NOT NULL CHECK (NOT isempty(effective_period)),
                CONSTRAINT ex_att_employee_schedule_no_overlap
                    EXCLUDE USING gist (company_id ext.gist_uuid_ops WITH =, employee_member_id ext.gist_uuid_ops WITH =, effective_period WITH &&)
            );
            ALTER TABLE attendance.employee_schedule_assignments ADD COLUMN IF NOT EXISTS employee_member_id uuid NULL;
            ALTER TABLE attendance.employee_schedule_assignments ADD COLUMN IF NOT EXISTS schedule_id uuid NULL;
            ALTER TABLE attendance.employee_schedule_assignments ADD COLUMN IF NOT EXISTS effective_period daterange NULL;
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint WHERE conname = 'ex_att_employee_schedule_no_overlap'
                ) THEN
                    ALTER TABLE attendance.employee_schedule_assignments
                        ADD CONSTRAINT ex_att_employee_schedule_no_overlap
                        EXCLUDE USING gist (company_id ext.gist_uuid_ops WITH =, employee_member_id ext.gist_uuid_ops WITH =, effective_period WITH &&);
                END IF;
            END $$;

            CREATE TABLE IF NOT EXISTS attendance.absence_requests (
                id                 uuid      PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id         uuid      NOT NULL,
                employee_member_id uuid      NOT NULL,
                kind               text      NOT NULL CHECK (kind IN ('vacation', 'sick_leave', 'maternity', 'unpaid_leave', 'business_trip', 'day_off')),
                t13_code           text      NOT NULL,
                period             daterange NOT NULL CHECK (NOT isempty(period) AND NOT lower_inf(period) AND NOT upper_inf(period)),
                status             text      NOT NULL DEFAULT 'requested' CHECK (status IN ('requested', 'approved', 'rejected', 'cancelled')),
                reason             text      NULL,
                version            bigint    NOT NULL DEFAULT 1
            );
            ALTER TABLE attendance.absence_requests ADD COLUMN IF NOT EXISTS employee_member_id uuid NULL;
            ALTER TABLE attendance.absence_requests ADD COLUMN IF NOT EXISTS t13_code text NOT NULL DEFAULT 'ОТ/09';
            ALTER TABLE attendance.absence_requests ADD COLUMN IF NOT EXISTS reason text NULL;
            ALTER TABLE attendance.absence_requests ADD COLUMN IF NOT EXISTS version bigint NOT NULL DEFAULT 1;
            CREATE INDEX IF NOT EXISTS idx_attendance_absences_emp ON attendance.absence_requests (company_id, employee_member_id, status);

            CREATE TABLE IF NOT EXISTS attendance.day_overrides (
                id                 uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id         uuid    NOT NULL,
                employee_member_id uuid    NOT NULL,
                work_date          date    NOT NULL,
                t13_code           text    NOT NULL,
                worked_minutes     integer NOT NULL DEFAULT 0 CHECK (worked_minutes >= 0),
                note               text    NULL,
                UNIQUE (company_id, employee_member_id, work_date)
            );
            ALTER TABLE attendance.day_overrides ADD COLUMN IF NOT EXISTS employee_member_id uuid NULL;
            ALTER TABLE attendance.day_overrides ADD COLUMN IF NOT EXISTS work_date date NULL;
            ALTER TABLE attendance.day_overrides ADD COLUMN IF NOT EXISTS t13_code text NOT NULL DEFAULT 'Я/01';
            ALTER TABLE attendance.day_overrides ADD COLUMN IF NOT EXISTS worked_minutes integer NOT NULL DEFAULT 0;
            ALTER TABLE attendance.day_overrides ADD COLUMN IF NOT EXISTS note text NULL;

            CREATE TABLE IF NOT EXISTS attendance.timesheet_periods (
                id           uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id   uuid        NOT NULL,
                period_month date        NOT NULL CHECK (date_trunc('month', period_month) = period_month),
                status       text        NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'locked', 'exported_t13')),
                t13_node_id  uuid        NULL,
                locked_at    timestamptz NULL,
                UNIQUE (company_id, period_month)
            );
            ALTER TABLE attendance.timesheet_periods ADD COLUMN IF NOT EXISTS period_month date NULL;
            ALTER TABLE attendance.timesheet_periods ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'open';
            ALTER TABLE attendance.timesheet_periods ADD COLUMN IF NOT EXISTS t13_node_id uuid NULL;
            ALTER TABLE attendance.timesheet_periods ADD COLUMN IF NOT EXISTS locked_at timestamptz NULL;

            CREATE TABLE IF NOT EXISTS attendance.timesheet_rows (
                id                 uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id         uuid    NOT NULL,
                period_id          uuid    NOT NULL REFERENCES attendance.timesheet_periods(id) ON DELETE CASCADE,
                employee_member_id uuid    NOT NULL,
                employee_full_name text    NOT NULL DEFAULT 'Employee',
                employee_position  text    NOT NULL DEFAULT 'Staff',
                personnel_number   text    NOT NULL DEFAULT '0001',
                worked_minutes     integer NOT NULL DEFAULT 0 CHECK (worked_minutes >= 0),
                worked_days        integer NOT NULL DEFAULT 0 CHECK (worked_days >= 0),
                absence_codes_json jsonb   NOT NULL DEFAULT '[]'::jsonb,
                UNIQUE (period_id, employee_member_id)
            );
            ALTER TABLE attendance.timesheet_rows ADD COLUMN IF NOT EXISTS employee_full_name text NOT NULL DEFAULT 'Employee';
            ALTER TABLE attendance.timesheet_rows ADD COLUMN IF NOT EXISTS employee_position text NOT NULL DEFAULT 'Staff';
            ALTER TABLE attendance.timesheet_rows ADD COLUMN IF NOT EXISTS personnel_number text NOT NULL DEFAULT '0001';
            ALTER TABLE attendance.timesheet_rows ADD COLUMN IF NOT EXISTS worked_minutes integer NOT NULL DEFAULT 0;
            ALTER TABLE attendance.timesheet_rows ADD COLUMN IF NOT EXISTS worked_days integer NOT NULL DEFAULT 0;
            ALTER TABLE attendance.timesheet_rows ADD COLUMN IF NOT EXISTS absence_codes_json jsonb NOT NULL DEFAULT '[]'::jsonb;
            SQL);

        foreach (self::COMPANY_SCOPED_TABLES as $table) {
            foreach (['select', 'insert', 'update', 'delete', 'system'] as $suffix) {
                $db->statement(sprintf('DROP POLICY IF EXISTS "p_%s_%s" ON "attendance"."%s"', $table, $suffix, $table));
                $db->statement(sprintf('DROP POLICY IF EXISTS "%s_%s" ON "attendance"."%s"', $table, $suffix, $table));
            }
            $db->statement(sprintf('DROP POLICY IF EXISTS "%s_maint" ON "attendance"."%s"', $table, $table));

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
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS attendance.timesheet_rows;
            DROP TABLE IF EXISTS attendance.timesheet_periods;
            DROP TABLE IF EXISTS attendance.day_overrides;
            DROP TABLE IF EXISTS attendance.absence_requests;
            DROP TABLE IF EXISTS attendance.employee_schedule_assignments;
            DROP TABLE IF EXISTS attendance.work_schedules;
            SQL);
    }
};
