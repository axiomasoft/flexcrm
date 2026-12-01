<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE comms.msg_erasure_jobs (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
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
                lease_token uuid,
                lease_until timestamptz,
                UNIQUE (company_id, idempotency_key),
                UNIQUE (company_id, id),
                CHECK ((lease_token IS NULL) = (lease_until IS NULL))
            );
            CREATE TABLE comms.msg_erasure_receipts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                erasure_job_id uuid NOT NULL UNIQUE,
                subject_hash text NOT NULL CHECK (subject_hash ~ '^[0-9a-f]{64}$'),
                outcome text NOT NULL CHECK (outcome IN ('completed', 'completed_with_legal_holds')),
                canonical_payload_jcs jsonb NOT NULL,
                signature_alg text NOT NULL DEFAULT 'ed25519-v1' CHECK (signature_alg = 'ed25519-v1'),
                signature bytea NOT NULL CHECK (octet_length(signature) = 64),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                FOREIGN KEY (company_id, erasure_job_id) REFERENCES comms.msg_erasure_jobs (company_id, id) ON DELETE RESTRICT
            );
            SQL);
        $scope = "account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid)
            AND company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)
            AND company_id = ANY ((SELECT NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[])::uuid[])";
        $roles = 'comms_social_runtime, comms_social_worker';
        foreach (['msg_erasure_jobs', 'msg_erasure_receipts'] as $table) {
            DB::unprepared("ALTER TABLE comms.{$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE comms.{$table} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON comms.{$table} FROM PUBLIC, {$roles};
                GRANT SELECT, INSERT ON comms.{$table} TO {$roles};
                CREATE POLICY erasure_select ON comms.{$table} FOR SELECT TO {$roles} USING ({$scope});
                CREATE POLICY erasure_insert ON comms.{$table} FOR INSERT TO {$roles} WITH CHECK ({$scope});");
        }
        DB::unprepared("GRANT UPDATE (status, phase, spaces_checked, cell_receipts_json, inventory_snapshot, checkpoint,
                    held_artifacts, lease_token, lease_until) ON comms.msg_erasure_jobs TO {$roles};
            CREATE POLICY erasure_update ON comms.msg_erasure_jobs FOR UPDATE TO {$roles} USING ({$scope}) WITH CHECK ({$scope});
            REVOKE UPDATE, DELETE, TRUNCATE ON comms.msg_erasure_receipts FROM {$roles};");
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE comms.msg_erasure_receipts, comms.msg_erasure_jobs');
    }
};
