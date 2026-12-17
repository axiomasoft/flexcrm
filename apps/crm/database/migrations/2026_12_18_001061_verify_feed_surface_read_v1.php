<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    private const string ROUTINE = 'access.verify_feed_surface_read_v1(uuid, uuid, uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint, bigint, bigint)';

    public function cell(): string
    {
        return 'crm';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'access';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{32}|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $account = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $company = RlsPolicyBuilder::gucUuidExpr('flexcrm.company_id');
        $actor = RlsPolicyBuilder::gucUuidExpr('flexcrm.actor_id');
        $role = RlsPolicyBuilder::gucUuidExpr('flexcrm.active_role_id');

        // FORCE RLS applies to the definer. A locking SELECT also needs an UPDATE policy.
        $scope = <<<SQL
            (SELECT session_user) IN ('feed_runtime', 'feed_worker')
            AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'scoped'
            AND (SELECT pg_catalog.current_setting('flexcrm.visible_company_ids', true)) = ARRAY[$company]::text
            SQL;
        $session = <<<SQL
            account_id = $account AND company_id = $company AND bound_company_id = $company
            AND principal_type = 'user' AND principal_id = $actor AND user_id = $actor
            AND active_role_id = $role AND channel = 'web_session' AND invalidated_at IS NULL
            SQL;
        $db->unprepared(<<<SQL
            CREATE POLICY feed_surface_session_lock ON access.active_role_sessions FOR UPDATE TO crm_core_owner
                USING ($scope AND $session) WITH CHECK (false);
            CREATE POLICY feed_surface_tree ON org.tree_meta FOR SELECT TO crm_core_owner USING (
                id = 1 AND $scope AND EXISTS (SELECT FROM access.active_role_sessions WHERE $session)
            );
            CREATE POLICY feed_surface_company ON org.companies FOR SELECT TO crm_core_owner USING (
                id = $company AND $scope AND EXISTS (SELECT FROM access.active_role_sessions WHERE $session)
            );
            SQL);

        $db->unprepared(<<<'SQL'
            CREATE FUNCTION access.verify_feed_surface_read_v1(
                p_account uuid, p_company uuid, p_actor uuid, p_role uuid, p_on_behalf_of uuid, p_session uuid, p_assignment uuid,
                p_revision bigint, p_session_epoch bigint, p_access_epoch bigint, p_scope_epoch bigint,
                p_hierarchy_epoch bigint, p_policy_epoch bigint
            ) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER VOLATILE SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                IF session_user NOT IN ('feed_runtime', 'feed_worker')
                    OR p_actor IS NULL OR p_company IS NULL OR p_role IS NULL OR p_account IS NULL
                    OR (session_user = 'feed_runtime' AND p_on_behalf_of IS NOT NULL)
                    OR (session_user = 'feed_worker' AND p_on_behalf_of IS DISTINCT FROM p_actor)
                    OR current_setting('flexcrm.company_mode', true) IS DISTINCT FROM 'scoped'
                    OR current_setting('flexcrm.account_id', true) IS DISTINCT FROM p_account::text
                    OR current_setting('flexcrm.company_id', true) IS DISTINCT FROM p_company::text
                    OR current_setting('flexcrm.visible_company_ids', true) IS DISTINCT FROM ARRAY[p_company]::text
                    OR current_setting('flexcrm.actor_id', true) IS DISTINCT FROM p_actor::text
                    OR current_setting('flexcrm.active_role_id', true) IS DISTINCT FROM p_role::text
                THEN RETURN false; END IF;

                PERFORM 1
                  FROM access.active_role_sessions s
                  JOIN access.user_role_assignments a ON a.id = s.assignment_id
                  JOIN access.epoch_fence f ON (f.company_id, f.principal_type, f.principal_id)
                      = (s.company_id, s.principal_type, s.principal_id)
                 WHERE s.id = p_session AND s.assignment_id = p_assignment AND s.account_id = p_account
                   AND s.company_id = p_company AND s.principal_type = 'user' AND s.principal_id = p_actor
                   AND s.active_role_id = p_role
                   FOR SHARE OF a, s, f NOWAIT;
                IF NOT FOUND THEN RETURN false; END IF;

                -- Re-read the owner versions after acquiring all three locks.
                RETURN EXISTS (
                    SELECT FROM access.active_role_sessions s
                      JOIN access.user_role_assignments a ON a.id = s.assignment_id
                          AND (a.company_id, a.principal_type, a.principal_id, a.role_id)
                              = (s.company_id, s.principal_type, s.principal_id, s.active_role_id)
                      JOIN access.roles r ON r.id = s.active_role_id AND r.account_id = s.account_id
                      JOIN access.epoch_fence f ON (f.company_id, f.principal_type, f.principal_id)
                          = (s.company_id, s.principal_type, s.principal_id)
                      JOIN org.company_members m ON m.company_id = s.company_id AND m.user_id = s.principal_id
                      JOIN org.users u ON u.id = m.user_id
                      JOIN org.companies c ON c.id = m.company_id
                      JOIN org.entitlement_cache e ON e.id = 1 AND e.account_id = s.account_id
                      JOIN org.tree_meta h ON h.id = 1
                     WHERE s.id = p_session AND s.assignment_id = p_assignment AND s.account_id = p_account
                       AND s.company_id = p_company AND s.bound_company_id = p_company
                       AND s.principal_type = 'user' AND s.principal_id = p_actor AND s.user_id = p_actor
                       AND s.active_role_id = p_role AND s.channel = 'web_session'
                       AND s.invalidated_at IS NULL AND (s.expires_at IS NULL OR s.expires_at > clock_timestamp())
                       AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > clock_timestamp())
                       AND r.azguard_panel = 'crm' AND NOT r.is_archived AND r.deleted_at IS NULL
                       AND (r.company_id IS NULL OR r.company_id = p_company)
                       AND u.status = 'active' AND u.deleted_at IS NULL AND u.seat_state = 'active'
                       AND c.deleted_at IS NULL AND m.deleted_at IS NULL
                       AND r.role_revision = p_revision AND s.bound_role_revision = p_revision
                       AND s.session_epoch = p_session_epoch AND f.access_epoch = p_access_epoch
                       AND f.org_scope_epoch = p_scope_epoch AND h.hierarchy_epoch = p_hierarchy_epoch
                       AND e.policy_epoch = p_policy_epoch AND e.expires_at > clock_timestamp()
                );
            EXCEPTION WHEN lock_not_available THEN
                RETURN false;
            END;
            $$;
            SQL);
        $db->unprepared('REVOKE ALL ON FUNCTION '.self::ROUTINE.' FROM PUBLIC');
        $db->unprepared('GRANT EXECUTE ON FUNCTION '.self::ROUTINE.' TO feed_runtime, feed_worker');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared('DROP FUNCTION '.self::ROUTINE);
        $db->unprepared(<<<'SQL'
            DROP POLICY feed_surface_company ON org.companies;
            DROP POLICY feed_surface_tree ON org.tree_meta;
            DROP POLICY feed_surface_session_lock ON access.active_role_sessions;
            SQL);
    }
};
