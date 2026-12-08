<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use Illuminate\Database\Connection;

final class FeedMembershipFunctions
{
    public function create(Connection $db, bool $deferDefinerOwnership = false): void
    {
        if (!$deferDefinerOwnership) {
            $db->statement('GRANT CREATE ON SCHEMA feed TO org_tree_reader');
        }
        $db->unprepared(<<<'SQL'
            GRANT SELECT, INSERT, UPDATE ON feed.feed_announcement_targets TO org_tree_reader;
            CREATE FUNCTION feed.sync_feed_announcement_membership_v1(p_user uuid, p_event text)
                RETURNS void LANGUAGE plpgsql SECURITY DEFINER
                SET search_path = pg_catalog, feed, ext, pg_temp AS $$
            DECLARE
                company uuid := NULLIF(current_setting('flexcrm.company_id', true),'')::uuid;
                companies uuid[] := NULLIF(current_setting('flexcrm.visible_company_ids', true),'')::uuid[];
            BEGIN
                IF NULLIF(current_setting('flexcrm.account_id', true),'')::uuid IS NULL
                    OR company IS NULL OR NOT coalesce(company = ANY(companies),false)
                    OR p_user IS NULL OR p_event NOT IN ('org.department_member.added','org.department_member.removed') THEN
                    RAISE EXCEPTION 'Invalid feed membership update' USING ERRCODE = '42501';
                END IF;

                WITH eligible AS MATERIALIZED (
                    SELECT p.post_id, p.published_at
                    FROM feed.feed_post_meta p
                    WHERE p.company_id = company AND p.requires_ack AND p.surface_kind IN ('company.feed','dept.feed')
                      AND (p.ack_valid_until IS NULL OR p.ack_valid_until > statement_timestamp())
                      AND EXISTS (
                          SELECT 1 FROM org.org_company_members cm JOIN org.org_users u ON u.id = cm.user_id
                          WHERE cm.company_id = company AND cm.user_id = p_user AND cm.deleted_at IS NULL
                            AND u.deleted_at IS NULL AND u.status = 'active' AND u.seat_state = 'active'
                      )
                      AND (p.surface_kind = 'company.feed' OR EXISTS (
                          SELECT 1 FROM org.org_department_members m
                          JOIN org.org_departments d ON d.id = m.department_id AND d.company_id = m.company_id
                          WHERE m.user_id = p_user AND m.company_id = company AND d.deleted_at IS NULL
                            AND (p.dept_path OPERATOR(ext.<@) d.path OR d.path OPERATOR(ext.<@) p.dept_path)
                      ))
                ), removed AS (
                    UPDATE feed.feed_announcement_targets t SET status = 'exempt_transferred',
                        exempted_at = statement_timestamp(), next_reminder_at = NULL
                    FROM feed.feed_post_meta p
                    WHERE t.user_id = p_user AND t.company_id = company AND t.status = 'pending'
                      AND p.post_id = t.post_id AND p.surface_kind IN ('company.feed','dept.feed')
                      AND NOT EXISTS (SELECT 1 FROM eligible e WHERE e.post_id = t.post_id)
                )
                INSERT INTO feed.feed_announcement_targets
                    (post_id, company_id, user_id, applicable_to_new_hires, next_reminder_at)
                SELECT p.post_id, company, p_user, p.applicable_to_new_hires, (
                    SELECT min(p.published_at + make_interval(hours => slot))
                    FROM unnest(p.reminder_schedule_hours) AS slot
                    WHERE p.published_at + make_interval(hours => slot) > statement_timestamp()
                )
                FROM feed.feed_post_meta p JOIN eligible e ON e.post_id = p.post_id
                WHERE p.applicable_to_new_hires AND p_event = 'org.department_member.added'
                ON CONFLICT (post_id, user_id) DO UPDATE SET status = 'pending',
                    exempted_at = NULL, next_reminder_at = excluded.next_reminder_at
                WHERE feed_announcement_targets.status = 'exempt_transferred';
            END $$;
            REVOKE ALL ON FUNCTION feed.sync_feed_announcement_membership_v1(uuid, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.sync_feed_announcement_membership_v1(uuid, text) TO feed_worker;
            SQL);
        if (!$deferDefinerOwnership) {
            $db->unprepared(<<<'SQL'
            ALTER FUNCTION feed.sync_feed_announcement_membership_v1(uuid, text) OWNER TO org_tree_reader;
            REVOKE CREATE ON SCHEMA feed FROM org_tree_reader;
            SQL);
        }
    }
}
