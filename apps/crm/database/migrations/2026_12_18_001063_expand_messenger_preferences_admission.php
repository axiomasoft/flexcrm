<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    private const string ROUTINE = 'access.verify_messenger_admission_v1(uuid, uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint, bigint, bigint, text, text, text)';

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
            (SELECT session_user) = 'messenger_worker'
            AND (SELECT pg_catalog.current_setting('messenger.admission_permission', true)) = 'notifications.inbox.view'
            AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'scoped'
            AND (SELECT pg_catalog.current_setting('flexcrm.visible_company_ids', true)) = ARRAY[$company]::text
            SQL;
        $session = <<<SQL
            account_id = $account AND company_id = $company AND bound_company_id = $company
            AND principal_type = 'user' AND principal_id = $actor AND user_id = $actor
            AND id = (SELECT NULLIF(pg_catalog.current_setting('messenger.recipient_session_id', true), '')::uuid)
            AND active_role_id = $role AND channel = 'web_session' AND invalidated_at IS NULL
            SQL;
        $db->unprepared(<<<SQL
            CREATE POLICY notification_recipient_session_lock ON access.active_role_sessions FOR UPDATE TO crm_core_owner
                USING ($scope AND $session) WITH CHECK (false);
            CREATE POLICY notification_recipient_grant ON access.role_permissions FOR SELECT TO crm_core_owner USING (
                account_id = $account AND role_id = $role AND (company_id IS NULL OR company_id = $company)
                AND $scope AND EXISTS (SELECT FROM access.active_role_sessions WHERE $session)
            );
            CREATE POLICY notification_recipient_tree ON org.tree_meta FOR SELECT TO crm_core_owner USING (
                id = 1 AND $scope AND EXISTS (SELECT FROM access.active_role_sessions WHERE $session)
            );
            CREATE POLICY notification_recipient_company ON org.companies FOR SELECT TO crm_core_owner USING (
                id = $company AND $scope AND EXISTS (SELECT FROM access.active_role_sessions WHERE $session)
            );
            SQL);

        $db->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION access.verify_messenger_admission_v1(
                p_account uuid, p_company uuid, p_actor uuid, p_role uuid, p_session uuid, p_assignment uuid,
                p_revision bigint, p_session_epoch bigint, p_access_epoch bigint, p_scope_epoch bigint,
                p_hierarchy_epoch bigint, p_policy_epoch bigint,
                p_permission text, p_incarnation text, p_generation text
            ) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER VOLATILE SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                IF session_user <> 'messenger_runtime'
                    OR current_setting('flexcrm.company_mode', true) IS DISTINCT FROM 'scoped'
                    OR current_setting('flexcrm.account_id', true) IS DISTINCT FROM p_account::text
                    OR current_setting('flexcrm.company_id', true) IS DISTINCT FROM p_company::text
                    OR p_incarnation IS NULL OR p_generation IS NULL OR p_permission IS NULL
                    OR current_setting('messenger.admission_permission', true) IS DISTINCT FROM p_permission
                    OR p_permission NOT IN (
                        'messenger.channel.read', 'messenger.message.post_internal', 'messenger.message.react',
                        'messenger.channel.search', 'messenger.message.edit', 'messenger.message.delete',
                        'messenger.channel.membership', 'messenger.channel.create',
                        'notifications.inbox.view', 'notifications.inbox.manage', 'notifications.preferences.manage'
                    )
                    OR current_setting('messenger.incarnation', true) IS DISTINCT FROM p_incarnation
                    OR current_setting('messenger.recovery_generation', true) IS DISTINCT FROM p_generation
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
                       AND u.status = 'active' AND u.deleted_at IS NULL AND u.seat_state <> 'deactivated'
                       AND c.deleted_at IS NULL AND m.deleted_at IS NULL
                       AND r.code = current_setting('flexcrm.active_role_slug', true)
                       AND r.role_revision = p_revision AND s.bound_role_revision = p_revision
                       AND s.session_epoch = p_session_epoch AND f.access_epoch = p_access_epoch
                       AND f.org_scope_epoch = p_scope_epoch AND h.hierarchy_epoch = p_hierarchy_epoch
                       AND e.policy_epoch = p_policy_epoch AND e.expires_at > clock_timestamp()
                       AND (p_permission IN ('notifications.inbox.view', 'notifications.inbox.manage', 'notifications.preferences.manage') OR EXISTS (
                           SELECT FROM access.role_permissions g
                            WHERE g.account_id = s.account_id AND g.role_id = r.id
                              AND g.permission_key = 'messenger.channel.read' AND g.effect = 'allow'
                              AND g.data_scope = 'company' AND (g.company_id IS NULL OR g.company_id = s.company_id)
                              AND g.abac_caveat IS NULL AND g.allowed_stage_ids IS NULL
                              AND COALESCE(g.condition_json, '{}') = '{}' AND COALESCE(g.stage_scope_json, '{}') = '{}'
                              AND g.field_policy_json IN ('{}', '{"default_mode":"read_write"}')
                              AND g.fls_overrides IN ('{}', '{"default_mode":"read_write"}')
                       ))
                       AND EXISTS (
                           SELECT FROM access.role_permissions g
                            WHERE g.account_id = s.account_id AND g.role_id = r.id
                              AND g.permission_key = p_permission AND g.effect = 'allow'
                              AND (g.data_scope = 'company' OR (
                                  p_permission IN ('notifications.inbox.view', 'notifications.inbox.manage', 'notifications.preferences.manage')
                                  AND g.data_scope = 'coassignee'
                              ))
                              AND (g.company_id IS NULL OR g.company_id = s.company_id)
                              AND g.abac_caveat IS NULL AND g.allowed_stage_ids IS NULL
                              AND COALESCE(g.condition_json, '{}') = '{}' AND COALESCE(g.stage_scope_json, '{}') = '{}'
                              AND g.field_policy_json IN ('{}', '{"default_mode":"read_write"}')
                              AND g.fls_overrides IN ('{}', '{"default_mode":"read_write"}')
                       )
                );
            EXCEPTION WHEN lock_not_available THEN
                RETURN false;
            END;
            $$;
            CREATE FUNCTION access.verify_notification_recipient_v1(
                p_account uuid, p_company uuid, p_actor uuid, p_role uuid, p_session uuid, p_assignment uuid,
                p_revision bigint, p_session_epoch bigint, p_access_epoch bigint, p_scope_epoch bigint,
                p_hierarchy_epoch bigint, p_policy_epoch bigint,
                p_permission text, p_incarnation text, p_generation text
            ) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER VOLATILE SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                IF session_user <> 'messenger_worker'
                    OR current_setting('flexcrm.company_mode', true) IS DISTINCT FROM 'scoped'
                    OR current_setting('flexcrm.account_id', true) IS DISTINCT FROM p_account::text
                    OR current_setting('flexcrm.company_id', true) IS DISTINCT FROM p_company::text
                    OR p_incarnation IS NULL OR p_generation IS NULL OR p_permission IS NULL
                    OR current_setting('messenger.admission_permission', true) IS DISTINCT FROM p_permission
                    OR p_permission IS DISTINCT FROM 'notifications.inbox.view'
                    OR current_setting('messenger.recipient_session_id', true) IS DISTINCT FROM p_session::text
                    OR current_setting('messenger.incarnation', true) IS DISTINCT FROM p_incarnation
                    OR current_setting('messenger.recovery_generation', true) IS DISTINCT FROM p_generation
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
                       AND u.status = 'active' AND u.deleted_at IS NULL AND u.seat_state <> 'deactivated'
                       AND c.deleted_at IS NULL AND m.deleted_at IS NULL
                       AND r.code = current_setting('flexcrm.active_role_slug', true)
                       AND r.role_revision = p_revision AND s.bound_role_revision = p_revision
                       AND s.session_epoch = p_session_epoch AND f.access_epoch = p_access_epoch
                       AND f.org_scope_epoch = p_scope_epoch AND h.hierarchy_epoch = p_hierarchy_epoch
                       AND e.policy_epoch = p_policy_epoch AND e.expires_at > clock_timestamp()
                       AND EXISTS (
                           SELECT FROM access.role_permissions g
                            WHERE g.account_id = s.account_id AND g.role_id = r.id
                              AND g.permission_key = p_permission AND g.effect = 'allow'
                              AND (g.data_scope = 'company' OR (
                                  p_permission IN ('notifications.inbox.view', 'notifications.inbox.manage', 'notifications.preferences.manage')
                                  AND g.data_scope = 'coassignee'
                              ))
                              AND (g.company_id IS NULL OR g.company_id = s.company_id)
                              AND g.abac_caveat IS NULL AND g.allowed_stage_ids IS NULL
                              AND COALESCE(g.condition_json, '{}') = '{}' AND COALESCE(g.stage_scope_json, '{}') = '{}'
                              AND g.field_policy_json IN ('{}', '{"default_mode":"read_write"}')
                              AND g.fls_overrides IN ('{}', '{"default_mode":"read_write"}')
                       )
                );
            EXCEPTION WHEN lock_not_available THEN
                RETURN NULL;
            END;
            $$;
            SQL);
        $db->unprepared('REVOKE ALL ON FUNCTION '.self::ROUTINE.' FROM PUBLIC');
        $db->unprepared('GRANT EXECUTE ON FUNCTION '.self::ROUTINE.' TO messenger_runtime');
        $worker = str_replace('verify_messenger_admission_v1', 'verify_notification_recipient_v1', self::ROUTINE);
        $db->unprepared('REVOKE ALL ON FUNCTION '.$worker.' FROM PUBLIC');
        $db->unprepared('GRANT USAGE ON SCHEMA access TO messenger_worker');
        $db->unprepared('GRANT EXECUTE ON FUNCTION '.$worker.' TO messenger_worker');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Preferences admission expansion requires a separate contract migration.');
    }
};
