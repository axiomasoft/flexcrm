<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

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
        return 'org';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->getConnection());
        if (!$db->pretending() && ($db->transactionLevel() === 0 || $db->scalar(<<<'SQL'
            SELECT pg_catalog.current_database() = ?
                AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                AND pg_catalog.to_regclass('public.tenant_binding') IS NOT NULL
            SQL, [$db->getDatabaseName()], false) !== true)) {
            throw new RuntimeException('Organization quota custody requires a PostgreSQL 19 tenant migration transaction.');
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_owner;
            CREATE POLICY p_org_company_members_owner_select ON org.org_company_members
                AS PERMISSIVE FOR SELECT TO crm_core_owner
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );

            CREATE POLICY p_org_entitlement_cache_owner_select ON org.org_entitlement_cache
                FOR SELECT TO crm_core_owner
                USING (account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid));

            CREATE OR REPLACE FUNCTION org.remove_member_v1(p_company_id uuid, p_user_id uuid)
            RETURNS TABLE(removed boolean, revocation_epoch bigint, seat_allocation_ref uuid)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, org, pg_temp
            AS $$
            DECLARE
                v_account uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_company uuid := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_visible uuid[] := COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
                v_target org.org_users%ROWTYPE;
                v_next_epoch bigint;
            BEGIN
                IF v_account IS NULL OR v_company IS NULL OR p_company_id IS DISTINCT FROM v_company
                    OR NOT (v_company = ANY(v_visible)) THEN
                    RAISE EXCEPTION 'tenant_scope_mismatch' USING ERRCODE = '42501';
                END IF;
                IF NOT pg_catalog.pg_try_advisory_xact_lock(
                    pg_catalog.hashtextextended('org:member-removal:' || v_account::text, 6101)
                ) THEN
                    RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
                END IF;

                SELECT u.* INTO v_target
                  FROM org.org_users u
                 WHERE u.id = p_user_id
                   AND u.deleted_at IS NULL
                   AND EXISTS (
                       SELECT 1
                         FROM org.org_company_members m
                        WHERE m.user_id = u.id
                          AND m.company_id = v_company
                          AND m.deleted_at IS NULL
                   )
                   FOR NO KEY UPDATE NOWAIT;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'resource_not_found' USING ERRCODE = 'P0002';
                END IF;
                IF v_target.status = 'removed' THEN
                    RETURN QUERY SELECT false, v_target.revocation_epoch, v_target.seat_allocation_ref;
                    RETURN;
                END IF;
                IF v_target.is_company_owner THEN
                    RAISE EXCEPTION 'owner_membership_change_forbidden' USING ERRCODE = 'P0001';
                END IF;

                v_next_epoch := v_target.revocation_epoch + 1;
                UPDATE org.org_users
                   SET status = 'removed',
                       seat_state = 'deactivated',
                       revocation_epoch = v_next_epoch,
                       updated_at = pg_catalog.clock_timestamp()
                 WHERE id = p_user_id;

                RETURN QUERY SELECT true, v_next_epoch, v_target.seat_allocation_ref;
            END;
            $$;

            CREATE OR REPLACE FUNCTION org.reconcile_seats_v1(p_limit numeric)
            RETURNS TABLE(user_id uuid, new_seat_state text)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, org, pg_temp
            AS $$
            DECLARE
                v_account uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_company uuid := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_visible uuid[] := COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
                v_actor uuid := NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid;
                v_limit jsonb;
                v_owners numeric(38,0);
                v_available numeric(38,0);
                v_index numeric(38,0) := 0;
                v_row record;
                v_freeze boolean;
                v_desired text;
            BEGIN
                IF v_account IS NULL OR v_company IS NULL OR NOT (v_company = ANY(v_visible))
                    OR pg_catalog.current_setting('flexcrm.active_role_slug', true) IS DISTINCT FROM 'company_owner'
                    OR NOT EXISTS (
                        SELECT 1 FROM org.org_users WHERE id = v_actor AND status = 'active' AND seat_state = 'active'
                            AND is_company_owner AND deleted_at IS NULL FOR SHARE NOWAIT
                    ) THEN
                    RAISE EXCEPTION 'tenant_scope_mismatch' USING ERRCODE = '42501';
                END IF;
                SELECT payload_json->'limits'->'org.seats.max' INTO v_limit
                  FROM org.org_entitlement_cache
                 WHERE id = 1 AND account_id = v_account AND expires_at >= pg_catalog.clock_timestamp()
                 FOR SHARE NOWAIT;
                IF v_limit IS NULL OR v_limit IS DISTINCT FROM
                    (CASE WHEN p_limit IS NULL THEN 'null'::jsonb ELSE pg_catalog.to_jsonb(p_limit::text) END) THEN
                    RAISE EXCEPTION 'entitlement_snapshot_stale' USING ERRCODE = 'P0001';
                END IF;
                IF NOT pg_catalog.pg_try_advisory_xact_lock(
                    pg_catalog.hashtextextended('org:member-removal:' || v_account::text, 6101)
                ) THEN
                    RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
                END IF;

                SELECT count(*)::numeric(38,0) INTO v_owners
                  FROM org.org_users
                 WHERE deleted_at IS NULL AND status = 'active' AND is_company_owner;
                v_available := CASE WHEN p_limit IS NULL THEN NULL ELSE p_limit - v_owners END;

                FOR v_row IN
                    SELECT id, seat_state
                      FROM org.org_users
                     WHERE deleted_at IS NULL AND status = 'active' AND NOT is_company_owner
                     ORDER BY created_at, id
                       FOR NO KEY UPDATE NOWAIT
                LOOP
                    v_freeze := v_available IS NOT NULL AND v_available <= v_index;
                    v_desired := CASE WHEN v_freeze THEN 'frozen_over_quota' ELSE 'active' END;
                    v_index := v_index + 1;
                    IF v_desired <> v_row.seat_state THEN
                        UPDATE org.org_users
                           SET seat_state = v_desired,
                               seat_frozen_at = CASE WHEN v_freeze THEN pg_catalog.clock_timestamp() ELSE NULL END,
                               revocation_epoch = revocation_epoch + 1,
                               updated_at = pg_catalog.clock_timestamp()
                         WHERE id = v_row.id;
                        user_id := v_row.id;
                        new_seat_state := v_desired;
                        RETURN NEXT;
                    END IF;
                END LOOP;
            END;
            $$;

            REVOKE ALL ON FUNCTION org.remove_member_v1(uuid, uuid) FROM PUBLIC;
            REVOKE ALL ON FUNCTION org.reconcile_seats_v1(numeric) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION org.remove_member_v1(uuid, uuid) TO crm_core_runtime, crm_core_worker;
            GRANT EXECUTE ON FUNCTION org.reconcile_seats_v1(numeric) TO crm_core_runtime, crm_core_worker;

            RESET ROLE;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_owner;
            DROP FUNCTION org.reconcile_seats_v1(numeric);
            DROP FUNCTION org.remove_member_v1(uuid, uuid);
            DROP POLICY p_org_entitlement_cache_owner_select ON org.org_entitlement_cache;
            DROP POLICY p_org_company_members_owner_select ON org.org_company_members;
            RESET ROLE;
            SQL);
    }
};
