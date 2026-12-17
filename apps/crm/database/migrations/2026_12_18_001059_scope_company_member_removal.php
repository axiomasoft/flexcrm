<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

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

    protected function targetSchema(): string
    {
        return 'org';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{32}|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            ALTER TABLE org.invitations
                ADD COLUMN delivery_status text NOT NULL DEFAULT 'unconfirmed' CHECK (delivery_status IN ('unconfirmed','sent','failed')),
                ADD COLUMN delivery_operation_id uuid,
                ADD COLUMN delivery_handle text;
            ALTER TABLE org.company_members ADD COLUMN removal_generation bigint NOT NULL DEFAULT 0;
            CREATE POLICY remove_company_member_target_read ON org.company_members
                FOR SELECT TO crm_core_owner USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.membership_remove_user', true), '')::uuid)
                );
            CREATE POLICY remove_company_member_active_update ON org.company_members
                FOR UPDATE TO crm_core_owner USING (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.membership_remove_user', true), '')::uuid)
                ) WITH CHECK (
                    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.membership_remove_user', true), '')::uuid)
                    AND deleted_at IS NOT NULL
                );

            CREATE POLICY remove_company_member_owner_role ON access.roles FOR SELECT TO crm_core_owner USING (
                account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
                AND is_system AND azguard_panel = 'crm' AND code = 'company_owner'
                AND NOT is_archived AND deleted_at IS NULL
                AND (company_id IS NULL OR company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
            );

            CREATE FUNCTION org.remove_company_member_v1(
                p_company_id uuid, p_user_id uuid, p_access_epoch bigint,
                p_incarnation text, p_recovery_generation text
            )
            RETURNS TABLE (membership_closed boolean, account_revoked boolean, revocation_epoch bigint, seat_allocation_ref uuid)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, org, pg_temp
            AS $removal$
            DECLARE
                v_account uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                v_company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
                v_actor uuid := NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;
                v_visible uuid[] := COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
                v_previous_target text := COALESCE(current_setting('flexcrm.membership_remove_user', true), '');
                v_target org.users%ROWTYPE;
                v_last boolean;
            BEGIN
                IF SESSION_USER <> 'crm_core_worker' OR v_account IS NULL OR v_company IS NULL OR v_actor IS NULL OR p_user_id IS NULL
                    OR p_company_id IS DISTINCT FROM v_company OR v_visible IS DISTINCT FROM ARRAY[v_company] OR current_setting('flexcrm.company_mode', true) IS DISTINCT FROM 'scoped'
                    OR NOT EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol = 'tenant.binding/1'
                        AND b.owner_id = 'tenant-postgres' AND b.resource_ref = 'account:' || v_account::text
                        AND b.incarnation = p_incarnation AND b.recovery_generation = p_recovery_generation) THEN
                    RAISE EXCEPTION 'tenant_scope_mismatch' USING ERRCODE = '42501';
                END IF;
                IF NOT pg_try_advisory_xact_lock(hashtextextended('org:member-removal:' || v_account::text, 6101)) THEN
                    RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
                END IF;
                -- Совпадает с блокировкой штатного guard от снятия последнего владельца Access.
                IF NOT pg_try_advisory_xact_lock(hashtextextended('acc:owner_lockout:' || v_company::text, 6201)) THEN
                    RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
                END IF;
                -- The signed registry identifies the worker. Only the lease settled in this
                -- transaction identifies the original human and their pinned decision.
                SELECT i.actor_id INTO v_actor FROM crm.operation_intents i
                WHERE i.operation_id = NULLIF(current_setting('flexcrm.membership_remove_operation', true), '')::uuid
                  AND i.kind = 'org.member.remove' AND i.subject_id = p_user_id AND i.company_id = v_company
                  AND i.account_id = v_account AND i.state = 'succeeded' AND i.xmin = pg_current_xact_id()::xid
                  AND i.payload->'claims'->>'access_epoch' = p_access_epoch::text;
                IF NOT EXISTS (SELECT FROM access.epoch_fence f WHERE f.company_id = v_company AND f.principal_type = 'user'
                    AND f.principal_id = v_actor AND f.access_epoch = p_access_epoch FOR SHARE NOWAIT) THEN
                    RAISE EXCEPTION 'authorization_changed' USING ERRCODE = '42501';
                END IF;
                -- Прежде чем открыть агрегат для служебной роли, подтвердить активную пару в видимой области.
                IF NOT EXISTS (SELECT FROM org.company_members m WHERE m.company_id = v_company
                    AND m.user_id = p_user_id AND m.deleted_at IS NULL) THEN
                    RAISE EXCEPTION 'resource_not_found' USING ERRCODE = 'P0002';
                END IF;
                SELECT u.* INTO STRICT v_target FROM org.users u WHERE u.id = p_user_id AND u.deleted_at IS NULL FOR UPDATE NOWAIT;
                -- is_company_owner в org.users относится к аккаунту. Для этого запрета
                -- проверяются живые бессрочные назначения владельца именно в целевой компании.
                IF EXISTS (SELECT FROM access.user_role_assignments a JOIN access.roles r ON r.id = a.role_id
                    WHERE a.company_id = v_company AND a.principal_type = 'user' AND a.principal_id = p_user_id
                      AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > statement_timestamp())
                      AND r.is_system AND r.code = 'company_owner' AND r.azguard_panel = 'crm'
                      AND NOT r.is_archived AND r.deleted_at IS NULL)
                    AND NOT EXISTS (SELECT FROM access.user_role_assignments a JOIN access.roles r ON r.id = a.role_id
                        JOIN org.company_members m ON m.company_id = a.company_id AND m.user_id = a.principal_id AND m.deleted_at IS NULL
                        JOIN org.users u ON u.id = m.user_id AND u.deleted_at IS NULL AND u.status = 'active' AND u.seat_state = 'active'
                        WHERE a.company_id = v_company AND a.principal_type = 'user' AND a.principal_id <> p_user_id
                          AND a.revoked_at IS NULL AND a.expires_at IS NULL
                          AND r.is_system AND r.code = 'company_owner' AND r.azguard_panel = 'crm'
                          AND NOT r.is_archived AND r.deleted_at IS NULL) THEN
                    RAISE EXCEPTION 'lockout_prevented.last_company_owner' USING ERRCODE = 'P0001';
                END IF;
                PERFORM set_config('flexcrm.membership_remove_user', p_user_id::text, true);
                UPDATE org.company_members m SET deleted_at = clock_timestamp(), is_default = false,
                    removal_generation = m.removal_generation + 1
                WHERE m.company_id = v_company AND m.user_id = p_user_id AND m.deleted_at IS NULL;
                IF NOT FOUND THEN RAISE EXCEPTION 'resource_not_found' USING ERRCODE = 'P0002'; END IF;
                -- Отсутствие соседней компании в visible_company_ids не влияет на решение.
                v_last := NOT EXISTS (SELECT FROM org.company_members m WHERE m.user_id = p_user_id AND m.deleted_at IS NULL);
                PERFORM set_config('flexcrm.membership_remove_user', v_previous_target, true);
                IF v_last AND v_target.is_company_owner THEN
                    RAISE EXCEPTION 'owner_membership_change_forbidden' USING ERRCODE = 'P0001';
                END IF;
                IF v_last THEN
                    UPDATE org.users u SET status = 'removed', seat_state = 'deactivated',
                        revocation_epoch = u.revocation_epoch + 1, updated_at = clock_timestamp()
                    WHERE u.id = p_user_id RETURNING u.revocation_epoch INTO v_target.revocation_epoch;
                END IF;
                RETURN QUERY SELECT true, v_last, v_target.revocation_epoch,
                    CASE WHEN v_last THEN v_target.seat_allocation_ref ELSE NULL::uuid END;
            END
            $removal$;
            REVOKE ALL ON FUNCTION org.remove_company_member_v1(uuid, uuid, bigint, text, text) FROM PUBLIC, crm_core_runtime;
            GRANT EXECUTE ON FUNCTION org.remove_company_member_v1(uuid, uuid, bigint, text, text) TO crm_core_worker;

            -- One account lock orders reservations, company removals and seat changes. A generation
            -- is stable across a successful resume, but never across another company/account removal.
            CREATE FUNCTION org.assert_invitation_issue_ready_v1(p_company uuid, p_address text)
            RETURNS text LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                account uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                actor uuid := NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;
                previous text := COALESCE(current_setting('flexcrm.membership_remove_user', true), '');
                recipient org.users%ROWTYPE;
                generation bigint;
            BEGIN
                IF account IS NULL OR actor IS NULL OR p_company IS NULL OR p_address IS NULL
                    OR p_address <> lower(btrim(p_address)) OR p_address = ''
                    OR p_company::text IS DISTINCT FROM current_setting('flexcrm.company_id', true)
                    OR current_setting('flexcrm.company_mode', true) IS DISTINCT FROM 'scoped'
                    OR current_setting('flexcrm.visible_company_ids', true) IS DISTINCT FROM ARRAY[p_company]::text
                    OR NOT EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol = 'tenant.binding/1'
                        AND b.owner_id = 'tenant-postgres' AND b.resource_ref = 'account:' || account::text)
                    OR NOT EXISTS (SELECT FROM org.company_members m JOIN org.users u ON u.id = m.user_id
                        WHERE m.user_id = actor AND m.company_id = p_company AND m.deleted_at IS NULL
                          AND u.deleted_at IS NULL AND u.status = 'active' AND u.seat_state = 'active') THEN
                    RAISE EXCEPTION 'invitation_scope_denied' USING ERRCODE = '42501';
                END IF;
                IF NOT pg_try_advisory_xact_lock(hashtextextended('org:member-removal:' || account::text, 6101)) THEN
                    RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
                END IF;
                SELECT u.* INTO recipient FROM org.users u WHERE u.email_normalized = p_address AND u.deleted_at IS NULL
                    FOR NO KEY UPDATE NOWAIT;
                IF NOT FOUND THEN RETURN 'initial'; END IF;
                PERFORM set_config('flexcrm.membership_remove_user', recipient.id::text, true);
                SELECT m.removal_generation INTO generation FROM org.company_members m
                    WHERE m.company_id = p_company AND m.user_id = recipient.id;
                IF recipient.status = 'removed' THEN
                    IF recipient.seat_state <> 'deactivated'
                        OR EXISTS (SELECT FROM org.company_members m WHERE m.user_id = recipient.id AND m.deleted_at IS NULL)
                        OR NOT integration.member_removal_confirmed_v1(account, recipient.id, recipient.revocation_epoch,
                            recipient.seat_allocation_ref) THEN
                        RAISE EXCEPTION 'previous_removal_pending' USING ERRCODE = '55P03';
                    END IF;
                    recipient.revocation_epoch := recipient.revocation_epoch + 1;
                END IF;
                PERFORM set_config('flexcrm.membership_remove_user', previous, true);
                RETURN recipient.id::text || ':' || recipient.revocation_epoch::text || ':' || COALESCE(generation, 0)::text;
            END $$;
            REVOKE ALL ON FUNCTION org.assert_invitation_issue_ready_v1(uuid, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION org.assert_invitation_issue_ready_v1(uuid, text) TO crm_core_runtime, crm_core_worker;

            CREATE FUNCTION org.resume_invitation_member_v1(p_invitation uuid, p_identity uuid, p_allocation uuid)
            RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                account uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
                actor uuid := NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;
                target org.users%ROWTYPE;
                previous text := COALESCE(current_setting('flexcrm.membership_remove_user', true), '');
                generation bigint;
                expected text;
            BEGIN
                IF account IS NULL OR company IS NULL OR actor IS NULL OR p_identity IS NULL
                    OR current_setting('flexcrm.company_mode', true) IS DISTINCT FROM 'scoped'
                    OR NOT EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol = 'tenant.binding/1'
                        AND b.owner_id = 'tenant-postgres' AND b.resource_ref = 'account:' || account::text)
                    OR current_setting('flexcrm.visible_company_ids', true) IS DISTINCT FROM ARRAY[company]::text
                    OR NOT EXISTS (SELECT FROM org.invitations i WHERE i.id = p_invitation AND i.company_id = company
                        AND i.invited_by_user_id = actor AND i.status = 'pending' AND i.expires_at > clock_timestamp()) THEN
                    RAISE EXCEPTION 'invitation_scope_denied' USING ERRCODE = '42501';
                END IF;
                IF NOT pg_try_advisory_xact_lock(hashtextextended('org:member-removal:' || account::text, 6101)) THEN
                    RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
                END IF;
                SELECT u.* INTO target FROM org.users u WHERE u.id = p_identity FOR NO KEY UPDATE NOWAIT;
                IF NOT FOUND THEN RETURN false; END IF;
                PERFORM set_config('flexcrm.membership_remove_user', target.id::text, true);
                SELECT m.removal_generation INTO generation FROM org.company_members m
                    WHERE m.company_id = company AND m.user_id = target.id;
                PERFORM set_config('flexcrm.membership_remove_user', previous, true);
                -- Older signed invitations predate generation receipts. Only an unrevoked
                -- initial membership may be admitted without a local generation witness.
                IF target.status = 'removed' OR target.revocation_epoch > 1 OR COALESCE(generation, 0) > 0 THEN
                    expected := org.assert_invitation_issue_ready_v1(company, target.email_normalized);
                    IF target.deleted_at IS NOT NULL OR NOT EXISTS (SELECT FROM org.invitations i WHERE i.id = p_invitation
                          AND lower(btrim(i.delivery_email)) = target.email_normalized)
                        OR NOT integration.invitation_generation_confirmed_v1(account, p_invitation, expected) THEN
                        RAISE EXCEPTION 'stale_invitation' USING ERRCODE = '55P03';
                    END IF;
                END IF;
                IF target.status <> 'removed' THEN RETURN false; END IF;
                IF p_allocation IS NULL THEN RETURN false; END IF;
                IF p_allocation = target.seat_allocation_ref THEN
                    RAISE EXCEPTION 'stale_allocation' USING ERRCODE = '55P03';
                END IF;
                UPDATE org.users SET status = 'active', seat_state = 'active', seat_allocation_ref = p_allocation,
                    seat_frozen_at = NULL, revocation_epoch = revocation_epoch + 1, updated_at = clock_timestamp()
                    WHERE id = p_identity;
                RETURN true;
            END $$;
            REVOKE ALL ON FUNCTION org.resume_invitation_member_v1(uuid, uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION org.resume_invitation_member_v1(uuid, uuid, uuid) TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Roll back the application first. Retain membership history and operation receipts.');
    }
};
