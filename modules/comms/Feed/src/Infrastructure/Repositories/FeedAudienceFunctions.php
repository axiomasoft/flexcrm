<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use Illuminate\Database\Connection;
use LogicException;

final class FeedAudienceFunctions
{
    public function create(Connection $db): void
    {
        if ($db->scalar("SELECT pg_catalog.pg_has_role(session_user, 'org_tree_reader', 'SET')", [], false) !== true) {
            throw new LogicException('Feed audience functions must be installed by the privileged tenant bootstrap.');
        }

        $db->unprepared(<<<'SQL'
            GRANT USAGE, CREATE ON SCHEMA social TO org_tree_reader;
            GRANT USAGE ON SCHEMA org TO org_tree_reader;
            GRANT SELECT (company_id, department_id, user_id) ON org.org_department_members TO org_tree_reader;
            GRANT SELECT (id, company_id, path, deleted_at) ON org.org_departments TO org_tree_reader;
            GRANT SELECT (company_id, user_id, deleted_at) ON org.org_company_members TO org_tree_reader;
            GRANT SELECT (id, status, seat_state, deleted_at) ON org.org_users TO org_tree_reader;
            GRANT SELECT ON social.feed_stream_entries, social.feed_post_meta,
                social.sck_group_members, social.sck_groups TO org_tree_reader;

            CREATE FUNCTION social.can_read_feed_audience_v1(
                p_company uuid, p_surface text, p_department ext.ltree, p_group uuid
            ) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, social, ext, pg_temp AS $$
                WITH ctx AS (
                    SELECT NULLIF(current_setting('flexcrm.account_id', true),'')::uuid AS account_id,
                           NULLIF(current_setting('flexcrm.actor_id', true),'')::uuid AS actor_id,
                           (SELECT NULLIF(current_setting('flexcrm.visible_company_ids', true),''))::uuid[] AS companies,
                           (SELECT current_setting('flexcrm.company_mode', true)) AS company_mode
                )
                SELECT EXISTS (
                    SELECT 1 FROM ctx
                     WHERE account_id IS NOT NULL AND actor_id IS NOT NULL
                       AND (
                         (p_company IS NULL AND p_surface = 'holding.feed' AND company_mode = 'holding_all')
                         OR (p_company = ANY(companies) AND (
                             p_surface = 'company.feed'
                             OR (p_surface = 'dept.feed' AND EXISTS (
                                 SELECT 1 FROM org.org_department_members m
                                 JOIN org.org_departments d ON d.id = m.department_id AND d.company_id = m.company_id
                                 WHERE m.user_id = ctx.actor_id AND m.company_id = p_company AND d.deleted_at IS NULL
                                   AND (p_department OPERATOR(ext.<@) d.path OR d.path OPERATOR(ext.<@) p_department)
                             ))
                             OR (p_surface = 'group.feed' AND EXISTS (
                                 SELECT 1 FROM social.sck_group_members m JOIN social.sck_groups g ON g.id = m.group_id
                                 WHERE m.group_id = p_group AND m.actor_ref = 'user:' || ctx.actor_id::text
                                   AND m.state = 'active' AND g.host_type = 'group'
                                   AND split_part(g.host_key, ':', 1) = p_company::text
                             ))
                         ))
                       )
                )
            $$;

            CREATE FUNCTION social.feed_department_matches_v1(p_company uuid, p_target uuid, p_path ext.ltree)
                RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, social, ext, pg_temp AS $$
                SELECT (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')) IS NOT NULL
                  AND p_company = (SELECT NULLIF(current_setting('flexcrm.company_id', true), ''))::uuid
                  AND EXISTS (SELECT 1 FROM org.org_departments d WHERE d.id = p_target AND d.company_id = p_company
                      AND d.deleted_at IS NULL AND d.path OPERATOR(ext.=) p_path)
            $$;

            CREATE FUNCTION social.search_feed_ids_v1(
                p_query text,
                p_dept_paths ext.ltree[] DEFAULT NULL,
                p_group_ids uuid[] DEFAULT NULL,
                p_limit integer DEFAULT 20
            )
                RETURNS TABLE(post_id uuid, rank numeric)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, social, org, ext, pg_temp AS $$
                WITH ctx AS (
                    SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid AS account_id,
                           NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid AS actor_id,
                           COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[] AS cids,
                           pg_catalog.current_setting('flexcrm.company_mode', true) AS company_mode
                ),
                q AS (
                    SELECT pg_catalog.websearch_to_tsquery('russian', left(p_query, 500)) ||
                           pg_catalog.websearch_to_tsquery('simple', left(p_query, 500)) AS terms
                )
                SELECT e.post_id, pg_catalog.ts_rank(e.search_vector, q.terms, 2)::numeric AS rank
                FROM social.feed_stream_entries e CROSS JOIN ctx CROSS JOIN q
                WHERE ctx.account_id IS NOT NULL AND ctx.actor_id IS NOT NULL
                  AND NOT e.is_erased AND e.search_vector @@ q.terms
                  AND ((e.company_id IS NULL AND e.surface_kind = 'holding.feed' AND ctx.company_mode = 'holding_all')
                       OR e.company_id = ANY(ctx.cids))
                  AND social.can_read_feed_audience_v1(e.company_id, e.surface_kind, e.dept_path, e.group_id)
                  AND (p_dept_paths IS NULL OR (e.surface_kind = 'dept.feed' AND e.dept_path IS NOT NULL AND e.dept_path OPERATOR(ext.<@) ANY(p_dept_paths)))
                  AND (p_group_ids IS NULL OR (e.surface_kind = 'group.feed' AND e.group_id IS NOT NULL AND e.group_id = ANY(p_group_ids)))
                ORDER BY rank DESC, e.published_at DESC, e.post_id DESC
                LIMIT least(greatest(coalesce(p_limit, 20), 1), 100)
            $$;

            CREATE FUNCTION social.feed_announcement_audience_v1(p_post uuid)
                RETURNS TABLE(user_id uuid)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, social, ext, pg_temp AS $$
                SELECT u.id FROM social.feed_post_meta p
                JOIN org.org_users u ON u.status = 'active' AND u.seat_state = 'active' AND u.deleted_at IS NULL
                WHERE p.post_id = p_post AND p.requires_ack
                  AND (SELECT NULLIF(current_setting('flexcrm.account_id', true),'')) IS NOT NULL
                  AND (SELECT NULLIF(current_setting('flexcrm.actor_id', true),''))::uuid = p.author_id
                  AND p.company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true),''))::uuid
                  AND social.can_read_feed_audience_v1(p.company_id, p.surface_kind, p.dept_path, p.group_id)
                  AND EXISTS (SELECT 1 FROM org.org_company_members cm
                      WHERE cm.company_id = p.company_id AND cm.user_id = u.id AND cm.deleted_at IS NULL)
                  AND (
                    p.surface_kind = 'company.feed'
                    OR (p.surface_kind = 'dept.feed' AND EXISTS (
                        SELECT 1 FROM org.org_department_members m
                        JOIN org.org_departments d ON d.id = m.department_id AND d.company_id = m.company_id
                        WHERE m.user_id = u.id AND m.company_id = p.company_id AND d.deleted_at IS NULL
                          AND (p.dept_path OPERATOR(ext.<@) d.path OR d.path OPERATOR(ext.<@) p.dept_path)
                    ))
                    OR (p.surface_kind = 'group.feed' AND EXISTS (
                        SELECT 1 FROM social.sck_group_members m JOIN social.sck_groups g ON g.id = m.group_id
                        WHERE m.group_id = p.group_id AND m.actor_ref = 'user:' || u.id::text
                          AND m.state = 'active' AND g.host_type = 'group'
                          AND split_part(g.host_key, ':', 1) = p.company_id::text
                    ))
                  )
            $$;

            REVOKE ALL ON FUNCTION social.can_read_feed_audience_v1(uuid, text, ext.ltree, uuid),
                social.search_feed_ids_v1(text, ext.ltree[], uuid[], integer), social.feed_announcement_audience_v1(uuid),
                social.feed_department_matches_v1(uuid, uuid, ext.ltree) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION social.can_read_feed_audience_v1(uuid, text, ext.ltree, uuid)
                TO comms_social_runtime, comms_social_worker;
            GRANT EXECUTE ON FUNCTION social.feed_announcement_audience_v1(uuid) TO comms_social_runtime;
            GRANT EXECUTE ON FUNCTION social.search_feed_ids_v1(text, ext.ltree[], uuid[], integer) TO comms_social_runtime;
            GRANT EXECUTE ON FUNCTION social.feed_department_matches_v1(uuid, uuid, ext.ltree) TO comms_social_runtime;
            ALTER FUNCTION social.feed_department_matches_v1(uuid, uuid, ext.ltree) OWNER TO org_tree_reader;
            ALTER FUNCTION social.can_read_feed_audience_v1(uuid, text, ext.ltree, uuid) OWNER TO org_tree_reader;
            ALTER FUNCTION social.search_feed_ids_v1(text, ext.ltree[], uuid[], integer) OWNER TO org_tree_reader;
            ALTER FUNCTION social.feed_announcement_audience_v1(uuid) OWNER TO org_tree_reader;
            REVOKE CREATE ON SCHEMA social FROM org_tree_reader;
            SQL);
    }
}
