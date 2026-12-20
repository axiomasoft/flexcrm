<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'crm'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'crm_core_owner'; }
    protected function targetSchema(): string { return 'calendar'; }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{16,32}|acc_[0-9a-f]{16}_sim_[0-9a-f]{8}|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            ALTER TABLE calendar.events
                ADD COLUMN IF NOT EXISTS all_day_days smallint CHECK (all_day_days BETWEEN 1 AND 366);

            CREATE TABLE calendar.personal_reminders (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                owner_id uuid NOT NULL,
                source_type text,
                source_id uuid,
                occurrence_key timestamptz CHECK (isfinite(occurrence_key)),
                offset_minutes integer CHECK (offset_minutes BETWEEN 0 AND 43200),
                fire_at timestamptz NOT NULL CHECK (isfinite(fire_at)),
                tzid text NOT NULL CHECK (length(tzid) BETWEEN 1 AND 64),
                state text NOT NULL DEFAULT 'scheduled' CHECK (state IN ('scheduled', 'fired', 'cancelled')),
                fired_at timestamptz,
                cancelled_at timestamptz,
                wakeup_id uuid,
                operation_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CHECK ((source_id IS NULL) = (source_type IS NULL)),
                CHECK (source_type IS NULL OR source_type IN ('task', 'event', 'deal')),
                CHECK (occurrence_key IS NULL OR source_type IS NOT DISTINCT FROM 'event'),
                CHECK (offset_minutes IS NULL OR source_id IS NOT NULL),
                CHECK ((state = 'fired') = (fired_at IS NOT NULL)),
                CHECK ((state = 'cancelled') = (cancelled_at IS NOT NULL)),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, operation_id)
            );

            CREATE INDEX personal_reminders_owner_idx
                ON calendar.personal_reminders (company_id, owner_id, fire_at, id);
            CREATE INDEX personal_reminders_source_idx
                ON calendar.personal_reminders (company_id, source_type, source_id, occurrence_key)
                WHERE state = 'scheduled' AND offset_minutes IS NOT NULL;
            CREATE INDEX personal_reminders_schedule_idx
                ON calendar.personal_reminders (company_id, fire_at, id)
                WHERE state = 'scheduled';

            ALTER TABLE calendar.personal_reminders ENABLE ROW LEVEL SECURITY;
            ALTER TABLE calendar.personal_reminders FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON calendar.personal_reminders FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE ON calendar.personal_reminders TO crm_core_runtime;
            GRANT SELECT, UPDATE, DELETE, MAINTAIN ON calendar.personal_reminders TO crm_core_maintenance;

            CREATE POLICY local_select ON calendar.personal_reminders
                FOR SELECT TO crm_core_runtime USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND owner_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                );
            CREATE POLICY local_insert ON calendar.personal_reminders
                FOR INSERT TO crm_core_runtime WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND owner_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                    AND state = 'scheduled'
                    AND version = 1
                );
            CREATE POLICY local_update ON calendar.personal_reminders
                FOR UPDATE TO crm_core_runtime
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND owner_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND owner_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                    AND state IN ('scheduled', 'cancelled')
                );
            CREATE POLICY personal_reminders_system_select ON calendar.personal_reminders
                AS PERMISSIVE FOR SELECT TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY personal_reminders_system_insert ON calendar.personal_reminders
                AS PERMISSIVE FOR INSERT TO crm_core_maintenance
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY personal_reminders_system_update ON calendar.personal_reminders
                AS PERMISSIVE FOR UPDATE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY personal_reminders_system_delete ON calendar.personal_reminders
                AS PERMISSIVE FOR DELETE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            CREATE POLICY personal_reminder_lease_owner_read ON tasks.wakeups
                FOR SELECT TO crm_core_owner USING (
                    company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND wakeup_type = 'cal.reminder.fire'
                    AND entity_type = 'cal.personal_reminder'
                );
            CREATE POLICY personal_reminder_lease_owner_lock ON tasks.wakeups
                FOR UPDATE TO crm_core_owner USING (
                    company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND wakeup_type = 'cal.reminder.fire'
                    AND entity_type = 'cal.personal_reminder'
                ) WITH CHECK (false);

            CREATE FUNCTION tasks.lock_personal_reminder_wakeup_v1(
                p_company uuid, p_id uuid, p_reminder uuid, p_owner uuid,
                p_version bigint, p_lease_owner text, p_lease_token bigint
            ) RETURNS boolean
            LANGUAGE sql VOLATILE SECURITY INVOKER
            SET search_path = pg_catalog, tasks, pg_temp
            BEGIN ATOMIC
                SELECT EXISTS (
                    SELECT FROM tasks.wakeups w
                    WHERE w.company_id = p_company
                      AND w.id = p_id
                      AND w.wakeup_type = 'cal.reminder.fire'
                      AND w.entity_type = 'cal.personal_reminder'
                      AND w.entity_id = p_reminder
                      AND w.status = 'leased'
                      AND w.lease_owner = p_lease_owner
                      AND w.lease_token = p_lease_token
                      AND w.lease_expires_at > pg_catalog.clock_timestamp()
                      AND w.payload_json @> pg_catalog.jsonb_build_object('owner_id', p_owner, 'version', p_version)
                    FOR NO KEY UPDATE NOWAIT
                );
            END;
            REVOKE ALL ON FUNCTION tasks.lock_personal_reminder_wakeup_v1(uuid, uuid, uuid, uuid, bigint, text, bigint)
                FROM PUBLIC, crm_core_runtime, crm_core_worker;

            CREATE POLICY fire_personal_reminder_owner_read ON calendar.personal_reminders
                FOR SELECT TO crm_core_owner USING (
                    company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                );
            CREATE POLICY fire_personal_reminder_owner_update ON calendar.personal_reminders
                FOR UPDATE TO crm_core_owner
                USING (
                    company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND state = 'scheduled'
                )
                WITH CHECK (
                    company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND state IN ('scheduled', 'fired', 'cancelled')
                );

            CREATE FUNCTION calendar.personal_reminder_recipient_eligible_v1(
                p_company uuid, p_owner uuid
            ) RETURNS boolean
            LANGUAGE plpgsql VOLATILE SECURITY INVOKER
            SET search_path = pg_catalog, org, access, pg_temp
            AS $elig$
            DECLARE
                cid uuid := COALESCE(
                    NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                    NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                )::uuid;
                aid uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
            BEGIN
                IF SESSION_USER <> 'crm_core_worker'
                    OR cid IS NULL
                    OR aid IS NULL
                    OR p_company IS DISTINCT FROM cid
                    OR cid <> ALL(COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))
                THEN
                    RETURN false;
                END IF;

                RETURN EXISTS (
                    SELECT 1
                      FROM org.company_members m
                      JOIN org.companies c
                        ON c.id = m.company_id
                       AND c.deleted_at IS NULL
                      JOIN org.users u
                        ON u.id = m.user_id
                       AND u.deleted_at IS NULL
                       AND u.status = 'active'
                       AND u.seat_state <> 'deactivated'
                      JOIN access.user_role_assignments a
                        ON a.company_id = m.company_id
                       AND a.principal_type = 'user'
                       AND a.principal_id = m.user_id
                       AND a.revoked_at IS NULL
                       AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.clock_timestamp())
                      JOIN access.roles r
                        ON r.id = a.role_id
                       AND r.account_id = aid
                       AND NOT r.is_archived
                       AND r.deleted_at IS NULL
                       AND (r.company_id IS NULL OR r.company_id = m.company_id)
                      JOIN access.role_permissions rp
                        ON rp.account_id = aid
                       AND rp.role_id = r.id
                       AND (rp.company_id IS NULL OR rp.company_id = m.company_id)
                       AND rp.effect = 'allow'
                       AND rp.permission_key IN ('calendar.reminder.view', 'calendar.reminder.manage')
                     WHERE m.company_id = p_company
                       AND m.user_id = p_owner
                       AND m.deleted_at IS NULL
                       AND NOT EXISTS (
                           SELECT 1
                             FROM access.role_permissions deny_rp
                            WHERE deny_rp.account_id = aid
                              AND deny_rp.role_id = r.id
                              AND (deny_rp.company_id IS NULL OR deny_rp.company_id = m.company_id)
                              AND deny_rp.effect = 'deny'
                              AND deny_rp.permission_key = rp.permission_key
                       )
                );
            END
            $elig$;
            REVOKE ALL ON FUNCTION calendar.personal_reminder_recipient_eligible_v1(uuid, uuid)
                FROM PUBLIC, crm_core_runtime;
            GRANT EXECUTE ON FUNCTION calendar.personal_reminder_recipient_eligible_v1(uuid, uuid)
                TO crm_core_worker;

            CREATE FUNCTION calendar.fire_personal_reminder_v1(
                p_company uuid, p_reminder uuid, p_owner uuid, p_version bigint,
                p_wakeup uuid, p_lease_owner text, p_lease_token bigint
            ) RETURNS boolean
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, calendar, tasks, org, access, pg_temp
            AS $fire$
            DECLARE
                cid uuid := COALESCE(
                    NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                    NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                )::uuid;
                aid uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
            BEGIN
                IF SESSION_USER <> 'crm_core_worker'
                    OR cid IS NULL
                    OR aid IS NULL
                    OR p_company IS DISTINCT FROM cid
                    OR cid <> ALL(COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))
                    OR NOT EXISTS (
                        SELECT FROM public.tenant_binding b
                        WHERE b.singleton
                          AND b.protocol = 'tenant.binding/1'
                          AND b.owner_id = 'tenant-postgres'
                          AND b.resource_ref = 'account:' || aid::text
                    ) THEN
                    RAISE EXCEPTION 'tenant_scope_mismatch' USING ERRCODE = '42501';
                END IF;
                IF NOT EXISTS (
                    SELECT 1
                      FROM org.company_members m
                      JOIN org.users u
                        ON u.id = m.user_id
                       AND u.deleted_at IS NULL
                       AND u.status = 'active'
                       AND u.seat_state <> 'deactivated'
                      JOIN access.user_role_assignments a
                        ON a.company_id = m.company_id
                       AND a.principal_type = 'user'
                       AND a.principal_id = m.user_id
                       AND a.revoked_at IS NULL
                       AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.clock_timestamp())
                     WHERE m.company_id = p_company
                       AND m.user_id = p_owner
                       AND m.deleted_at IS NULL
                ) THEN
                    RETURN false;
                END IF;
                IF NOT tasks.lock_personal_reminder_wakeup_v1(
                    p_company, p_wakeup, p_reminder, p_owner, p_version, p_lease_owner, p_lease_token
                ) THEN
                    RETURN false;
                END IF;
                WITH candidate AS (
                    SELECT r.id
                    FROM calendar.personal_reminders r
                    WHERE r.company_id = p_company
                      AND r.id = p_reminder
                      AND r.owner_id = p_owner
                      AND r.version = p_version
                      AND r.wakeup_id = p_wakeup
                      AND r.state = 'scheduled'
                      AND r.fire_at <= pg_catalog.clock_timestamp()
                    FOR NO KEY UPDATE NOWAIT
                )
                UPDATE calendar.personal_reminders r
                   SET state = 'fired',
                       fired_at = pg_catalog.clock_timestamp(),
                       version = r.version + 1,
                       updated_at = pg_catalog.clock_timestamp()
                  FROM candidate c
                 WHERE r.company_id = p_company
                   AND r.id = c.id;
                RETURN FOUND;
            END
            $fire$;
            REVOKE ALL ON FUNCTION calendar.fire_personal_reminder_v1(uuid, uuid, uuid, bigint, uuid, text, bigint)
                FROM PUBLIC, crm_core_runtime;
            GRANT EXECUTE ON FUNCTION calendar.fire_personal_reminder_v1(uuid, uuid, uuid, bigint, uuid, text, bigint)
                TO crm_core_worker;

            CREATE FUNCTION calendar.lock_relative_reminders_for_source_v1(
                p_company uuid,
                p_source_type text,
                p_source_id uuid,
                p_occurrence_key timestamptz,
                p_include_from_occurrence boolean
            ) RETURNS TABLE (
                id uuid,
                owner_id uuid,
                offset_minutes integer,
                version bigint,
                occurrence_key timestamptz
            )
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, calendar, pg_temp
            AS $lock_rel$
            DECLARE
                cid uuid := COALESCE(
                    NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                    NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                )::uuid;
                aid uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
            BEGIN
                IF SESSION_USER <> 'crm_core_runtime'
                    OR cid IS NULL
                    OR aid IS NULL
                    OR p_company IS DISTINCT FROM cid
                    OR cid <> ALL(COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))
                    OR NOT EXISTS (
                        SELECT FROM public.tenant_binding b
                        WHERE b.singleton
                          AND b.protocol = 'tenant.binding/1'
                          AND b.owner_id = 'tenant-postgres'
                          AND b.resource_ref = 'account:' || aid::text
                    ) THEN
                    RAISE EXCEPTION 'tenant_scope_mismatch' USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT r.id, r.owner_id, r.offset_minutes, r.version, r.occurrence_key
                  FROM calendar.personal_reminders r
                 WHERE r.company_id = p_company
                   AND r.source_type = p_source_type
                   AND r.source_id = p_source_id
                   AND r.state = 'scheduled'
                   AND r.offset_minutes IS NOT NULL
                   AND (
                       p_occurrence_key IS NULL
                       OR (p_include_from_occurrence AND r.occurrence_key >= p_occurrence_key)
                       OR (NOT p_include_from_occurrence AND r.occurrence_key = p_occurrence_key)
                   )
                 ORDER BY r.id ASC
                 FOR UPDATE NOWAIT;
            END
            $lock_rel$;
            REVOKE ALL ON FUNCTION calendar.lock_relative_reminders_for_source_v1(uuid, text, uuid, timestamptz, boolean)
                FROM PUBLIC, crm_core_worker;
            GRANT EXECUTE ON FUNCTION calendar.lock_relative_reminders_for_source_v1(uuid, text, uuid, timestamptz, boolean)
                TO crm_core_runtime;

            CREATE FUNCTION calendar.apply_relative_reminder_recalc_v1(
                p_company uuid,
                p_reminder uuid,
                p_expected_version bigint,
                p_new_source_id uuid,
                p_new_occurrence_key timestamptz,
                p_new_fire_at timestamptz,
                p_new_wakeup_id uuid
            ) RETURNS boolean
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, calendar, pg_temp
            AS $apply_rel$
            DECLARE
                cid uuid := COALESCE(
                    NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                    NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                )::uuid;
                aid uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
            BEGIN
                IF SESSION_USER <> 'crm_core_runtime'
                    OR cid IS NULL
                    OR aid IS NULL
                    OR p_company IS DISTINCT FROM cid
                    OR cid <> ALL(COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))
                    OR NOT EXISTS (
                        SELECT FROM public.tenant_binding b
                        WHERE b.singleton
                          AND b.protocol = 'tenant.binding/1'
                          AND b.owner_id = 'tenant-postgres'
                          AND b.resource_ref = 'account:' || aid::text
                    ) THEN
                    RAISE EXCEPTION 'tenant_scope_mismatch' USING ERRCODE = '42501';
                END IF;

                IF p_new_fire_at IS NULL THEN
                    UPDATE calendar.personal_reminders r
                       SET state = 'cancelled',
                           cancelled_at = pg_catalog.clock_timestamp(),
                           wakeup_id = NULL,
                           version = r.version + 1,
                           updated_at = pg_catalog.clock_timestamp()
                     WHERE r.company_id = p_company
                       AND r.id = p_reminder
                       AND r.version = p_expected_version
                       AND r.state = 'scheduled'
                       AND r.offset_minutes IS NOT NULL;
                ELSE
                    UPDATE calendar.personal_reminders r
                       SET source_id = COALESCE(p_new_source_id, r.source_id),
                           occurrence_key = COALESCE(p_new_occurrence_key, r.occurrence_key),
                           fire_at = p_new_fire_at,
                           wakeup_id = p_new_wakeup_id,
                           version = r.version + 1,
                           updated_at = pg_catalog.clock_timestamp()
                     WHERE r.company_id = p_company
                       AND r.id = p_reminder
                       AND r.version = p_expected_version
                       AND r.state = 'scheduled'
                       AND r.offset_minutes IS NOT NULL;
                END IF;
                RETURN FOUND;
            END
            $apply_rel$;
            REVOKE ALL ON FUNCTION calendar.apply_relative_reminder_recalc_v1(uuid, uuid, bigint, uuid, timestamptz, timestamptz, uuid)
                FROM PUBLIC, crm_core_worker;
            GRANT EXECUTE ON FUNCTION calendar.apply_relative_reminder_recalc_v1(uuid, uuid, bigint, uuid, timestamptz, timestamptz, uuid)
                TO crm_core_runtime;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Disable personal reminders and retain reminder records during application rollback.');
    }
};
