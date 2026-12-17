-- F1.10 — 2026_12_18_001059_scope_company_member_removal.php.
-- Узкий доступ к tenant binding устанавливается в F1.11 перед этой миграцией.
-- Worker принимает авторизованную команду Organization и перепроверяет решение Access.
-- Доступ к definer из обычного HTTP runtime закрыт, включая подставленный GUC.
-- Приглашение, возобновление членства, снятие членства и аккаунтный revoke берут
-- одинаковый xact lock до любых изменений. Владелец Access применяет итог своей операцией.
SET LOCAL ROLE crm_core_owner;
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
        OR p_company_id IS DISTINCT FROM v_company OR NOT (v_company = ANY(v_visible))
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
    UPDATE org.company_members m SET deleted_at = clock_timestamp(), is_default = false
    WHERE m.company_id = v_company AND m.user_id = p_user_id AND m.deleted_at IS NULL;
    IF NOT FOUND THEN RAISE EXCEPTION 'resource_not_found' USING ERRCODE = 'P0002'; END IF;
    -- Отсутствие соседней компании в visible_company_ids не влияет на решение.
    v_last := NOT EXISTS (SELECT FROM org.company_members m WHERE m.user_id = p_user_id AND m.deleted_at IS NULL);
    PERFORM set_config('flexcrm.membership_remove_user', v_previous_target, true);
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
RESET ROLE;
