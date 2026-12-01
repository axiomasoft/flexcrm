<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use Illuminate\Support\Facades\DB;

final class RealtimeAudienceFunction
{
    public function install(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT USAGE, CREATE ON SCHEMA audit TO org_tree_reader;
            CREATE FUNCTION audit.can_subscribe_realtime_scope_v1(p_type text, p_resource uuid) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
                WITH ctx AS (
                    SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid AS account,
                           NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid AS actor,
                           NULLIF(current_setting('flexcrm.active_role_id', true), '')::uuid AS role,
                           NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[] AS companies
                )
                SELECT EXISTS (
                    SELECT 1 FROM ctx
                    JOIN org.org_users u ON u.id = ctx.actor AND u.status = 'active'
                        AND u.seat_state = 'active' AND u.deleted_at IS NULL
                    JOIN org.org_company_members cm ON cm.user_id = u.id AND cm.deleted_at IS NULL
                        AND cm.company_id = ANY(ctx.companies)
                    WHERE ctx.account IS NOT NULL AND ctx.role IS NOT NULL AND
                        CASE p_type
                        WHEN 'company' THEN cm.company_id = p_resource
                        WHEN 'dept' THEN EXISTS (
                            SELECT 1 FROM org.org_department_members m
                            JOIN org.org_departments d ON d.id = m.department_id AND d.company_id = m.company_id
                            WHERE m.department_id = p_resource AND m.company_id = cm.company_id AND m.user_id = u.id AND d.deleted_at IS NULL
                        )
                        WHEN 'group' THEN EXISTS (
                            SELECT 1 FROM social.sck_group_members m JOIN social.sck_groups g ON g.id = m.group_id
                            WHERE m.group_id = p_resource AND m.actor_ref = 'user:' || u.id::text AND m.state = 'active'
                                AND g.host_type = 'group' AND split_part(g.host_key, ':', 1) = cm.company_id::text
                        )
                        ELSE false
                        END
                )
            $$;
            REVOKE ALL ON FUNCTION audit.can_subscribe_realtime_scope_v1(text, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION audit.can_subscribe_realtime_scope_v1(text, uuid) TO comms_social_runtime;
            ALTER FUNCTION audit.can_subscribe_realtime_scope_v1(text, uuid) OWNER TO org_tree_reader;
            REVOKE CREATE ON SCHEMA audit FROM org_tree_reader;
            SQL);
    }
}
