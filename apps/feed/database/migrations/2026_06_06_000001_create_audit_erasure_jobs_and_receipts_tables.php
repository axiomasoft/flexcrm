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
        return 'feed';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'feed_owner';
    }

    protected function targetSchema(): string
    {
        return 'audit';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    private const array FEED_ERASURE_TABLES = [
        'feed.feed_post_meta' => ['SELECT', 'UPDATE'],
        'feed.feed_backend_bindings' => ['SELECT'],
        'feed.feed_stream_entries' => ['SELECT', 'UPDATE'],
        'feed.feed_post_mentions' => ['SELECT', 'DELETE'],
        'feed.feed_announcements_ack' => ['SELECT', 'DELETE'],
        'feed.feed_announcement_targets' => ['SELECT', 'DELETE'],
        'feed.feed_poll_participation' => ['SELECT', 'DELETE'],
        'feed.feed_poll_public_votes' => ['SELECT', 'DELETE'],
    ];

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE audit.sys_erasure_jobs (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                idempotency_key varchar(96) NOT NULL,
                subject_id uuid NOT NULL,
                subject_type text NOT NULL CHECK (subject_type IN ('user', 'external_contact')),
                erasure_mode text NOT NULL CHECK (erasure_mode IN ('anonymize_business_context', 'full_purge')),
                status text NOT NULL DEFAULT 'preflight' CHECK (status IN ('preflight', 'preflight_failed',
                    'running', 'awaiting_cell_completion', 'completed', 'completed_with_legal_holds', 'failed')),
                phase smallint NOT NULL DEFAULT 1 CHECK (phase BETWEEN 1 AND 6),
                spaces_checked text[] NOT NULL DEFAULT '{}',
                cell_receipts_json jsonb NOT NULL DEFAULT '{}',
                inventory_snapshot jsonb NOT NULL DEFAULT '{}',
                checkpoint jsonb NOT NULL DEFAULT '{}',
                held_artifacts jsonb NOT NULL DEFAULT '[]',
                requested_by uuid,
                lease_token uuid,
                lease_until timestamptz,
                next_attempt_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, idempotency_key),
                UNIQUE (company_id, id),
                CHECK ((lease_token IS NULL) = (lease_until IS NULL))
            );
            CREATE INDEX sys_erasure_pending ON audit.sys_erasure_jobs (account_id, next_attempt_at, id)
                WHERE status IN ('preflight', 'preflight_failed', 'running', 'awaiting_cell_completion');
            CREATE TABLE audit.sys_erasure_receipts (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                erasure_job_id uuid NOT NULL UNIQUE,
                subject_hash text NOT NULL CHECK (subject_hash ~ '^[0-9a-f]{64}$'),
                outcome text NOT NULL CHECK (outcome IN ('completed', 'completed_with_legal_holds')),
                canonical_payload_jcs jsonb NOT NULL,
                signature_alg text NOT NULL DEFAULT 'ed25519-v1' CHECK (signature_alg = 'ed25519-v1'),
                signature bytea NOT NULL CHECK (octet_length(signature) = 64),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                FOREIGN KEY (company_id, erasure_job_id) REFERENCES audit.sys_erasure_jobs (company_id, id) ON DELETE RESTRICT
            );
            CREATE INDEX sys_erasure_receipts_company_idx ON audit.sys_erasure_receipts (company_id, erasure_job_id);
            SQL);

        $companyActive = "(SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''), NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)";
        $scope = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
            AND company_id = {$companyActive}
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])";
        $workerScope = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
            AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'
            AND company_id = {$companyActive}";
        $deny = "false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $roles = 'feed_runtime, feed_worker';

        foreach (['sys_erasure_jobs', 'sys_erasure_receipts'] as $table) {
            $db->unprepared("ALTER TABLE audit.{$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE audit.{$table} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON audit.{$table} FROM PUBLIC, {$roles};
                GRANT SELECT, INSERT ON audit.{$table} TO {$roles};
                GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE audit.{$table} TO feed_maintenance;
                GRANT SELECT ON TABLE audit.{$table} TO flexcrm_archiver, flexcrm_replicator;
                CREATE POLICY erasure_select ON audit.{$table} AS PERMISSIVE FOR SELECT TO {$roles} USING ({$scope});
                CREATE POLICY erasure_insert ON audit.{$table} AS PERMISSIVE FOR INSERT TO {$roles} WITH CHECK ({$scope});
                CREATE POLICY erasure_maintenance ON audit.{$table} AS PERMISSIVE FOR ALL TO feed_maintenance USING (true) WITH CHECK (true);");
        }

        $db->unprepared(<<<SQL
            GRANT UPDATE (status, phase, spaces_checked, cell_receipts_json, inventory_snapshot, checkpoint,
                    held_artifacts, lease_token, lease_until, next_attempt_at) ON audit.sys_erasure_jobs TO {$roles};
            CREATE POLICY erasure_update ON audit.sys_erasure_jobs AS PERMISSIVE FOR UPDATE TO {$roles} USING ({$scope}) WITH CHECK ({$scope});
            CREATE POLICY erasure_delete ON audit.sys_erasure_jobs AS PERMISSIVE FOR DELETE TO {$roles} USING ({$deny});
            CREATE POLICY erasure_receipt_update ON audit.sys_erasure_receipts AS PERMISSIVE FOR UPDATE TO {$roles} USING ({$deny}) WITH CHECK ({$deny});
            CREATE POLICY erasure_receipt_delete ON audit.sys_erasure_receipts AS PERMISSIVE FOR DELETE TO {$roles} USING ({$deny});
            REVOKE UPDATE, DELETE, TRUNCATE ON audit.sys_erasure_receipts FROM {$roles};

            CREATE POLICY erasure_worker_scan ON audit.sys_erasure_jobs AS PERMISSIVE FOR SELECT TO feed_worker
                USING (account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
                    AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'
                    AND ({$companyActive} IS NULL OR company_id = {$companyActive}));
            CREATE POLICY erasure_worker_update ON audit.sys_erasure_jobs AS PERMISSIVE FOR UPDATE TO feed_worker
                USING ({$workerScope}) WITH CHECK ({$workerScope});
            CREATE POLICY erasure_worker_receipt_read ON audit.sys_erasure_receipts AS PERMISSIVE FOR SELECT TO feed_worker
                USING ({$workerScope});
            CREATE POLICY erasure_worker_receipt_insert ON audit.sys_erasure_receipts AS PERMISSIVE FOR INSERT TO feed_worker
                WITH CHECK ({$workerScope});
            SQL);

        $this->feedErasurePolicies($db);
    }

    private function feedErasurePolicies(ConnectionInterface $db): void
    {
        $company = "(SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''), NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)";
        $binding = <<<SQL
            (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'
            AND EXISTS (SELECT 1 FROM audit.sys_erasure_jobs job
                WHERE job.id = (SELECT NULLIF(pg_catalog.current_setting('audit.erasure_job', true), '')::uuid)
                    AND job.lease_token = (SELECT NULLIF(pg_catalog.current_setting('audit.erasure_lease', true), '')::uuid)
                    AND job.company_id = {$company}
                    AND job.phase IN (4, 5) AND job.lease_until > statement_timestamp())
            SQL;

        foreach (self::FEED_ERASURE_TABLES as $table => $commands) {
            $scope = "company_id = {$company} AND {$binding}";
            foreach ($commands as $command) {
                $policy = 'subject_erasure_'.strtolower($command);
                $check = $command === 'UPDATE' ? "WITH CHECK ({$scope})" : '';
                $db->unprepared("CREATE POLICY {$policy} ON {$table} FOR {$command} TO feed_worker USING ({$scope}) {$check};");
                if ($command === 'DELETE') {
                    $db->unprepared("GRANT {$command} ON {$table} TO feed_worker;");
                }
            }
        }

        $db->unprepared('GRANT UPDATE (author_id, title, body_plain, body_document, is_erased) ON feed.feed_stream_entries TO feed_worker');

        $postScope = "split_part(host_key, ':', 1) = {$company}::text AND {$binding}";
        $revisionScope = "EXISTS (SELECT 1 FROM feed.sck_posts p WHERE p.id = sck_post_revisions.post_id
            AND split_part(p.host_key, ':', 1) = {$company}::text) AND {$binding}";

        foreach (['feed.sck_posts' => $postScope, 'feed.sck_post_revisions' => $revisionScope] as $table => $scope) {
            $db->unprepared("CREATE POLICY subject_erasure_select ON {$table} FOR SELECT TO feed_worker USING ({$scope});
                CREATE POLICY subject_erasure_update ON {$table} FOR UPDATE TO feed_worker USING ({$scope}) WITH CHECK ({$scope});");
        }
        $db->unprepared("CREATE POLICY subject_erasure_insert ON feed.sck_post_revisions FOR INSERT TO feed_worker
            WITH CHECK ({$revisionScope});");
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        foreach (self::FEED_ERASURE_TABLES as $table => $commands) {
            foreach ($commands as $command) {
                $policy = 'subject_erasure_'.strtolower($command);
                $db->unprepared("DROP POLICY IF EXISTS {$policy} ON {$table};");
                if ($command === 'DELETE') {
                    $db->unprepared("REVOKE DELETE ON {$table} FROM feed_worker;");
                }
            }
        }

        $db->unprepared(<<<'SQL'
            REVOKE UPDATE (author_id, title, body_plain, body_document, is_erased) ON feed.feed_stream_entries FROM feed_worker;
            DROP POLICY IF EXISTS subject_erasure_insert ON feed.sck_post_revisions;
            DROP POLICY IF EXISTS subject_erasure_update ON feed.sck_post_revisions;
            DROP POLICY IF EXISTS subject_erasure_select ON feed.sck_post_revisions;
            DROP POLICY IF EXISTS subject_erasure_update ON feed.sck_posts;
            DROP POLICY IF EXISTS subject_erasure_select ON feed.sck_posts;
            DROP TABLE IF EXISTS audit.sys_erasure_receipts, audit.sys_erasure_jobs;
            SQL);
    }
};
