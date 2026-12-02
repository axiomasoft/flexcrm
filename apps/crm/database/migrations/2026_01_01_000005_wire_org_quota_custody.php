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
            ALTER TABLE org.org_users ADD COLUMN seat_allocation_ref uuid;
            ALTER TABLE org.org_companies ADD COLUMN capacity_allocation_ref uuid;

            CREATE POLICY p_org_users_quota_select ON org.org_users
                FOR SELECT TO crm_core_owner
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')) IS NOT NULL);
            CREATE POLICY p_org_users_quota_insert ON org.org_users
                FOR INSERT TO crm_core_owner
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')) IS NOT NULL);
            CREATE POLICY p_org_users_quota_update ON org.org_users
                FOR UPDATE TO crm_core_owner
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')) IS NOT NULL)
                WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')) IS NOT NULL);
            CREATE POLICY p_org_invitation_quota_select ON org.org_invitations
                FOR SELECT TO crm_core_owner
                USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));

            CREATE FUNCTION org.finalize_invitation_seat_v1(
                p_invitation uuid, p_identity uuid, p_allocation uuid, p_name text, p_email text,
                p_locale text, p_timezone text, p_profile_version bigint
            ) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, org, pg_temp
            AS $$
            DECLARE
                v_company uuid := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
                v_existing org.org_users%ROWTYPE;
            BEGIN
                IF NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '') IS NULL
                    OR v_company IS NULL OR p_allocation IS NULL
                    OR NOT (v_company = ANY(COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]
                    )))
                    OR NOT EXISTS (
                        SELECT 1 FROM org.org_invitations
                        WHERE id = p_invitation AND company_id = v_company AND status = 'pending'
                            AND expires_at > pg_catalog.clock_timestamp()
                    ) THEN
                    RAISE EXCEPTION 'invitation_seat_scope_denied' USING ERRCODE = '42501';
                END IF;

                SELECT * INTO v_existing FROM org.org_users WHERE id = p_identity FOR NO KEY UPDATE NOWAIT;
                IF FOUND THEN
                    IF v_existing.status <> 'active' OR v_existing.deleted_at IS NOT NULL
                        OR v_existing.seat_state <> 'active' THEN
                        RAISE EXCEPTION 'membership_revoked' USING ERRCODE = 'P0001';
                    END IF;
                    IF v_existing.seat_allocation_ref IS NOT NULL AND v_existing.seat_allocation_ref <> p_allocation THEN
                        RAISE EXCEPTION 'seat_already_allocated' USING ERRCODE = 'P0001';
                    END IF;
                    UPDATE org.org_users SET seat_allocation_ref = p_allocation
                    WHERE id = p_identity AND seat_allocation_ref IS NULL;
                    RETURN false;
                END IF;

                INSERT INTO org.org_users (
                    id, full_name, email, locale, timezone, profile_version, revocation_epoch, seat_allocation_ref
                ) VALUES (p_identity, p_name, p_email, p_locale, p_timezone, p_profile_version, 1, p_allocation);
                RETURN true;
            END;
            $$;
            REVOKE ALL ON FUNCTION org.finalize_invitation_seat_v1(uuid, uuid, uuid, text, text, text, text, bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION org.finalize_invitation_seat_v1(uuid, uuid, uuid, text, text, text, text, bigint)
                TO crm_core_runtime, crm_core_worker;

            CREATE FUNCTION org.exchange_quota_seats_v1(p_freeze uuid, p_activate uuid) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, org, pg_temp
            AS $$
            DECLARE
                v_account uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                v_actor uuid := NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid;
                v_freeze org.org_users%ROWTYPE;
                v_activate org.org_users%ROWTYPE;
                v_count integer;
            BEGIN
                IF v_account IS NULL
                    OR COALESCE(pg_catalog.current_setting('flexcrm.company_mode', true), '') NOT IN ('scoped', 'holding_all')
                    OR pg_catalog.current_setting('flexcrm.active_role_slug', true) IS DISTINCT FROM 'company_owner'
                    OR NOT EXISTS (
                        SELECT 1 FROM org.org_users WHERE id = v_actor AND status = 'active' AND seat_state = 'active'
                            AND is_company_owner AND deleted_at IS NULL FOR SHARE NOWAIT
                    ) THEN
                    RAISE EXCEPTION 'seat_exchange_scope_denied' USING ERRCODE = '42501';
                END IF;
                IF p_freeze IS NULL OR p_activate IS NULL OR p_freeze = p_activate THEN
                    RAISE EXCEPTION 'invalid_seat_exchange' USING ERRCODE = '22023';
                END IF;
                IF NOT pg_catalog.pg_try_advisory_xact_lock(
                    pg_catalog.hashtextextended('org:member-removal:' || v_account::text, 6101)
                ) THEN
                    RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
                END IF;
                PERFORM id FROM org.org_users WHERE id IN (p_freeze, p_activate)
                    ORDER BY id FOR NO KEY UPDATE NOWAIT;
                SELECT * INTO v_freeze FROM org.org_users WHERE id = p_freeze AND status = 'active' AND deleted_at IS NULL;
                SELECT * INTO v_activate FROM org.org_users WHERE id = p_activate AND status = 'active' AND deleted_at IS NULL;
                IF v_freeze.id IS NULL OR v_activate.id IS NULL OR v_freeze.is_company_owner THEN
                    RAISE EXCEPTION 'invalid_seat_exchange' USING ERRCODE = 'P0001';
                END IF;
                IF v_freeze.seat_state = 'frozen_over_quota' AND v_activate.seat_state = 'active' THEN
                    RETURN 0;
                END IF;
                IF v_freeze.seat_state <> 'active' OR v_activate.seat_state <> 'frozen_over_quota' THEN
                    RAISE EXCEPTION 'invalid_seat_exchange' USING ERRCODE = 'P0001';
                END IF;

                UPDATE org.org_users
                   SET seat_state = CASE WHEN id = p_freeze THEN 'frozen_over_quota' ELSE 'active' END,
                       seat_frozen_at = CASE WHEN id = p_freeze THEN pg_catalog.clock_timestamp() ELSE NULL END,
                       updated_at = pg_catalog.clock_timestamp(), revocation_epoch = revocation_epoch + 1
                 WHERE id IN (p_freeze, p_activate);
                GET DIAGNOSTICS v_count = ROW_COUNT;
                IF v_count <> 2 THEN
                    RAISE EXCEPTION 'invalid_seat_exchange' USING ERRCODE = 'P0001';
                END IF;
                RETURN 1;
            END;
            $$;
            REVOKE ALL ON FUNCTION org.exchange_quota_seats_v1(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION org.exchange_quota_seats_v1(uuid, uuid) TO crm_core_runtime, crm_core_worker;
            RESET ROLE;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP FUNCTION org.exchange_quota_seats_v1(uuid, uuid);
            DROP FUNCTION org.finalize_invitation_seat_v1(uuid, uuid, uuid, text, text, text, text, bigint);
            DROP POLICY p_org_invitation_quota_select ON org.org_invitations;
            DROP POLICY p_org_users_quota_update ON org.org_users;
            DROP POLICY p_org_users_quota_insert ON org.org_users;
            DROP POLICY p_org_users_quota_select ON org.org_users;
            ALTER TABLE org.org_companies DROP COLUMN capacity_allocation_ref;
            ALTER TABLE org.org_users DROP COLUMN seat_allocation_ref;
            SQL);
    }
};
