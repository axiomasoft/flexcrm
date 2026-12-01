<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array ERASURE_TABLES = [
        'comms.msg_entity_channels' => ['SELECT'],
        'comms.msg_entity_subscriptions' => ['SELECT', 'DELETE'],
        'social.feed_post_meta' => ['SELECT', 'UPDATE'],
        'social.feed_backend_bindings' => ['SELECT'],
        'social.feed_stream_entries' => ['SELECT', 'UPDATE'],
        'social.feed_post_mentions' => ['SELECT', 'DELETE'],
        'social.feed_announcements_ack' => ['SELECT', 'DELETE'],
        'social.feed_announcement_targets' => ['SELECT', 'DELETE'],
        'social.feed_poll_participation' => ['SELECT', 'DELETE'],
        'social.feed_poll_public_votes' => ['SELECT', 'DELETE'],
        'audit.ntf_notifications' => ['SELECT', 'DELETE'],
        'audit.ntf_preferences' => ['SELECT', 'DELETE'],
        'audit.ntf_realtime_delivery_intents' => ['SELECT', 'DELETE'],
        'comms.msg_realtime_publish_intents' => ['SELECT', 'DELETE'],
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE comms.webhook_deliveries ADD COLUMN operation_id uuid, ADD COLUMN attempt_headers jsonb,
                ADD COLUMN dispatch_after timestamptz NOT NULL DEFAULT '-infinity';
            ALTER TABLE comms.webhook_subscriptions ADD COLUMN operator_id uuid;
            GRANT UPDATE (operation_id, attempt_headers, dispatch_after) ON comms.webhook_deliveries TO comms_social_worker;
            GRANT UPDATE (operator_id) ON comms.webhook_subscriptions TO comms_social_runtime, comms_social_worker;
            CREATE INDEX webhook_expired ON comms.webhook_deliveries (account_id, lease_until, id) WHERE status = 'delivering';
            CREATE POLICY webhook_worker_scan ON comms.webhook_deliveries FOR SELECT TO comms_social_worker
                USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid)
                    AND (SELECT current_setting('flexcrm.company_mode', true)) = 'system'
                    AND (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid) IS NULL);
            CREATE POLICY webhook_worker_scan ON comms.webhook_subscriptions FOR SELECT TO comms_social_worker
                USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid)
                    AND (SELECT current_setting('flexcrm.company_mode', true)) = 'system'
                    AND (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid) IS NULL);

            ALTER TABLE comms.msg_erasure_jobs ADD COLUMN requested_by uuid,
                ADD COLUMN next_attempt_at timestamptz NOT NULL DEFAULT clock_timestamp();
            CREATE INDEX msg_erasure_pending ON comms.msg_erasure_jobs (account_id, next_attempt_at, id)
                WHERE status IN ('preflight', 'preflight_failed', 'running', 'awaiting_cell_completion');
            GRANT UPDATE (next_attempt_at) ON comms.msg_erasure_jobs TO comms_social_runtime, comms_social_worker;

            CREATE POLICY erasure_worker_scan ON comms.msg_erasure_jobs FOR SELECT TO comms_social_worker
                USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid)
                    AND (SELECT current_setting('flexcrm.company_mode', true)) = 'system'
                    AND ((SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid) IS NULL
                        OR company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)));
            CREATE POLICY erasure_worker_update ON comms.msg_erasure_jobs FOR UPDATE TO comms_social_worker
                USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid)
                    AND (SELECT current_setting('flexcrm.company_mode', true)) = 'system'
                    AND company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid));
            CREATE POLICY erasure_worker_receipt_read ON comms.msg_erasure_receipts FOR SELECT TO comms_social_worker
                USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid)
                    AND (SELECT current_setting('flexcrm.company_mode', true)) = 'system'
                    AND company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid));
            CREATE POLICY erasure_worker_receipt_insert ON comms.msg_erasure_receipts FOR INSERT TO comms_social_worker
                WITH CHECK (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid)
                    AND (SELECT current_setting('flexcrm.company_mode', true)) = 'system'
                    AND company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid));
            SQL);
        $this->erasurePolicies();
    }

    private function erasurePolicies(): void
    {
        $binding = <<<'SQL'
            (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'
            AND EXISTS (SELECT 1 FROM comms.msg_erasure_jobs job
                WHERE job.id = (SELECT NULLIF(pg_catalog.current_setting('comms.erasure_job', true), '')::uuid)
                    AND job.lease_token = (SELECT NULLIF(pg_catalog.current_setting('comms.erasure_lease', true), '')::uuid)
                    AND job.company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND job.phase IN (4, 5) AND job.lease_until > statement_timestamp())
            SQL;
        $company = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        foreach (self::ERASURE_TABLES as $table => $commands) {
            $scope = "company_id = {$company} AND {$binding}";
            foreach ($commands as $command) {
                $policy = 'subject_erasure_'.strtolower($command);
                $check = $command === 'UPDATE' ? "WITH CHECK ({$scope})" : '';
                DB::unprepared("CREATE POLICY {$policy} ON {$table} FOR {$command} TO comms_social_worker USING ({$scope}) {$check};");
                if ($command === 'DELETE') {
                    DB::unprepared("GRANT {$command} ON {$table} TO comms_social_worker;");
                }
            }
        }
        DB::unprepared('GRANT UPDATE (author_id, title, body_plain, body_document, is_erased)
            ON social.feed_stream_entries TO comms_social_worker');
        $postScope = "split_part(host_key, ':', 1) = {$company}::text AND {$binding}";
        $revisionScope = "EXISTS (SELECT 1 FROM social.sck_posts p WHERE p.id = sck_post_revisions.post_id
            AND split_part(p.host_key, ':', 1) = {$company}::text) AND {$binding}";
        foreach (['social.sck_posts' => $postScope, 'social.sck_post_revisions' => $revisionScope] as $table => $scope) {
            DB::unprepared("CREATE POLICY subject_erasure_select ON {$table} FOR SELECT TO comms_social_worker USING ({$scope});
                CREATE POLICY subject_erasure_update ON {$table} FOR UPDATE TO comms_social_worker USING ({$scope}) WITH CHECK ({$scope});");
        }
        DB::unprepared("CREATE POLICY subject_erasure_insert ON social.sck_post_revisions FOR INSERT TO comms_social_worker
            WITH CHECK ({$revisionScope});");
        DB::unprepared("CREATE POLICY subject_erasure_delete ON comms.msg_attachment_intents FOR DELETE TO comms_social_worker
            USING (company_id = {$company} AND {$binding});
            GRANT DELETE ON comms.msg_attachment_intents TO comms_social_worker;");
    }

    public function down(): void
    {
        foreach (self::ERASURE_TABLES as $table => $commands) {
            foreach ($commands as $command) {
                $policy = 'subject_erasure_'.strtolower($command);
                DB::unprepared("DROP POLICY {$policy} ON {$table};");
                if ($command === 'DELETE' && $table !== 'comms.msg_entity_subscriptions') {
                    DB::unprepared("REVOKE DELETE ON {$table} FROM comms_social_worker;");
                }
            }
        }
        DB::unprepared(<<<'SQL'
            DROP POLICY subject_erasure_delete ON comms.msg_attachment_intents;
            REVOKE DELETE ON comms.msg_attachment_intents FROM comms_social_worker;
            REVOKE UPDATE (author_id, title, body_plain, body_document, is_erased) ON social.feed_stream_entries FROM comms_social_worker;
            DROP POLICY subject_erasure_insert ON social.sck_post_revisions;
            DROP POLICY subject_erasure_update ON social.sck_post_revisions;
            DROP POLICY subject_erasure_select ON social.sck_post_revisions;
            DROP POLICY subject_erasure_update ON social.sck_posts;
            DROP POLICY subject_erasure_select ON social.sck_posts;
            DROP POLICY webhook_worker_scan ON comms.webhook_deliveries;
            DROP POLICY webhook_worker_scan ON comms.webhook_subscriptions;
            DROP INDEX comms.webhook_expired;
            ALTER TABLE comms.webhook_deliveries DROP COLUMN operation_id, DROP COLUMN attempt_headers, DROP COLUMN dispatch_after;
            ALTER TABLE comms.webhook_subscriptions DROP COLUMN operator_id;
            DROP POLICY erasure_worker_receipt_insert ON comms.msg_erasure_receipts;
            DROP POLICY erasure_worker_receipt_read ON comms.msg_erasure_receipts;
            DROP POLICY erasure_worker_update ON comms.msg_erasure_jobs;
            DROP POLICY erasure_worker_scan ON comms.msg_erasure_jobs;
            DROP INDEX comms.msg_erasure_pending;
            ALTER TABLE comms.msg_erasure_jobs DROP COLUMN next_attempt_at, DROP COLUMN requested_by;
            SQL);
    }
};
