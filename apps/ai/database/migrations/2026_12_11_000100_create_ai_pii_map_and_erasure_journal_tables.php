<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'ai';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'ai_gateway_owner';
    }

    protected function targetSchema(): string
    {
        return 'ai';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ai AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;

            -- 1. 152-FZ reversible PII tokenization vault (XChaCha20-Poly1305 + PAE AAD + 32B blind index)
            CREATE TABLE IF NOT EXISTS ai.ai_pii_map (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                token_short_id varchar(20) NOT NULL,
                pii_category varchar(24) NOT NULL
                    CHECK (pii_category IN ('PERSON', 'PHONE', 'EMAIL', 'INN_FL', 'SNILS', 'PASSPORT_RF', 'CARD_PAN', 'ADDRESS')),
                hmac_blind_index bytea NOT NULL CHECK (octet_length(hmac_blind_index) = 32),
                encrypted_payload bytea NOT NULL CHECK (octet_length(encrypted_payload) >= 42),
                dek_version smallint NOT NULL DEFAULT 1 CHECK (dek_version > 0),
                subject_entity_type varchar(48),
                subject_entity_id uuid,
                created_by_actor_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                expires_at timestamptz NOT NULL DEFAULT (pg_catalog.clock_timestamp() + interval '90 days'),
                CONSTRAINT ai_pii_map_company_token_uk UNIQUE (company_id, pii_category, token_short_id),
                CONSTRAINT ai_pii_map_company_blind_uk UNIQUE (company_id, hmac_blind_index)
            );

            -- Idempotent expand path when upgrading from legacy 2026_07_03_000001 ai.ai_pii_map schema
            ALTER TABLE ai.ai_pii_map ADD COLUMN IF NOT EXISTS token_short_id varchar(20);
            ALTER TABLE ai.ai_pii_map ADD COLUMN IF NOT EXISTS pii_category varchar(24);
            ALTER TABLE ai.ai_pii_map ADD COLUMN IF NOT EXISTS hmac_blind_index bytea;
            ALTER TABLE ai.ai_pii_map ADD COLUMN IF NOT EXISTS encrypted_payload bytea;
            ALTER TABLE ai.ai_pii_map ADD COLUMN IF NOT EXISTS dek_version smallint NOT NULL DEFAULT 1;
            ALTER TABLE ai.ai_pii_map ADD COLUMN IF NOT EXISTS subject_entity_type varchar(48);
            ALTER TABLE ai.ai_pii_map ADD COLUMN IF NOT EXISTS subject_entity_id uuid;
            ALTER TABLE ai.ai_pii_map ADD COLUMN IF NOT EXISTS created_by_actor_id uuid;
            ALTER TABLE ai.ai_pii_map ALTER COLUMN created_at SET DEFAULT pg_catalog.clock_timestamp();
            ALTER TABLE ai.ai_pii_map ALTER COLUMN expires_at SET DEFAULT (pg_catalog.clock_timestamp() + interval '90 days');

            DO $$
            DECLARE
                legacy_col text;
            BEGIN
                FOREACH legacy_col IN ARRAY ARRAY[
                    'scope_type', 'scope_id', 'category', 'slot_code', 'placeholder_key',
                    'session_blind_hmac', 'subject_erasure_hmac', 'ciphertext',
                    'gcm_nonce', 'gcm_tag', 'kms_key_version'
                ] LOOP
                    IF EXISTS (
                        SELECT 1
                        FROM information_schema.columns
                        WHERE table_schema = 'ai'
                          AND table_name = 'ai_pii_map'
                          AND column_name = legacy_col
                          AND is_nullable = 'NO'
                    ) THEN
                        EXECUTE format('ALTER TABLE ai.ai_pii_map ALTER COLUMN %I DROP NOT NULL', legacy_col);
                    END IF;
                END LOOP;

                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'ai.ai_pii_map'::regclass
                      AND conname = 'ai_pii_map_pii_category_e103_chk'
                ) THEN
                    ALTER TABLE ai.ai_pii_map
                        ADD CONSTRAINT ai_pii_map_pii_category_e103_chk
                        CHECK (pii_category IS NULL OR pii_category IN ('PERSON', 'PHONE', 'EMAIL', 'INN_FL', 'SNILS', 'PASSPORT_RF', 'CARD_PAN', 'ADDRESS'));
                END IF;

                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'ai.ai_pii_map'::regclass
                      AND conname = 'ai_pii_map_hmac_blind_index_len_chk'
                ) THEN
                    ALTER TABLE ai.ai_pii_map
                        ADD CONSTRAINT ai_pii_map_hmac_blind_index_len_chk
                        CHECK (hmac_blind_index IS NULL OR octet_length(hmac_blind_index) = 32);
                END IF;

                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'ai.ai_pii_map'::regclass
                      AND conname = 'ai_pii_map_encrypted_payload_len_chk'
                ) THEN
                    ALTER TABLE ai.ai_pii_map
                        ADD CONSTRAINT ai_pii_map_encrypted_payload_len_chk
                        CHECK (encrypted_payload IS NULL OR octet_length(encrypted_payload) >= 42);
                END IF;

                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'ai.ai_pii_map'::regclass
                      AND conname = 'ai_pii_map_dek_version_pos_chk'
                ) THEN
                    ALTER TABLE ai.ai_pii_map
                        ADD CONSTRAINT ai_pii_map_dek_version_pos_chk
                        CHECK (dek_version > 0);
                END IF;

                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'ai.ai_pii_map'::regclass
                      AND conname = 'ai_pii_map_e103_required_cols_chk'
                ) THEN
                    IF EXISTS (
                        SELECT 1
                        FROM information_schema.columns
                        WHERE table_schema = 'ai'
                          AND table_name = 'ai_pii_map'
                          AND column_name = 'placeholder_key'
                    ) AND EXISTS (
                        SELECT 1
                        FROM information_schema.columns
                        WHERE table_schema = 'ai'
                          AND table_name = 'ai_pii_map'
                          AND column_name = 'ciphertext'
                    ) THEN
                        ALTER TABLE ai.ai_pii_map
                            ADD CONSTRAINT ai_pii_map_e103_required_cols_chk
                            CHECK (
                                (
                                    token_short_id IS NOT NULL
                                    AND pii_category IS NOT NULL
                                    AND hmac_blind_index IS NOT NULL
                                    AND encrypted_payload IS NOT NULL
                                    AND created_by_actor_id IS NOT NULL
                                )
                                OR (
                                    placeholder_key IS NOT NULL
                                    AND ciphertext IS NOT NULL
                                )
                            );
                    ELSE
                        ALTER TABLE ai.ai_pii_map
                            ADD CONSTRAINT ai_pii_map_e103_required_cols_chk
                            CHECK (
                                token_short_id IS NOT NULL
                                AND pii_category IS NOT NULL
                                AND hmac_blind_index IS NOT NULL
                                AND encrypted_payload IS NOT NULL
                                AND created_by_actor_id IS NOT NULL
                            );
                    END IF;
                END IF;

                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'ai.ai_pii_map'::regclass
                      AND conname = 'ai_pii_map_company_token_uk'
                ) THEN
                    ALTER TABLE ai.ai_pii_map
                        ADD CONSTRAINT ai_pii_map_company_token_uk
                        UNIQUE (company_id, pii_category, token_short_id);
                END IF;

                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'ai.ai_pii_map'::regclass
                      AND conname = 'ai_pii_map_company_blind_uk'
                ) THEN
                    ALTER TABLE ai.ai_pii_map
                        ADD CONSTRAINT ai_pii_map_company_blind_uk
                        UNIQUE (company_id, hmac_blind_index);
                END IF;
            END
            $$;

            CREATE INDEX IF NOT EXISTS ai_pii_map_subject_idx
                ON ai.ai_pii_map (company_id, subject_entity_type, subject_entity_id)
                WHERE subject_entity_id IS NOT NULL;
            CREATE INDEX IF NOT EXISTS ai_pii_map_expires_at_idx
                ON ai.ai_pii_map (expires_at);

            -- 2. Append-only 152-FZ PII erasure journal (Roskomnadzor Order No. 179, 3-year retention)
            CREATE TABLE IF NOT EXISTS ai.ai_pii_erasure_journal (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                subject_identifier_ref varchar(255) NOT NULL,
                destroyed_categories text[] NOT NULL,
                is_system_name varchar(128) NOT NULL DEFAULT 'ИСПДн FlexCRM (подсистема AI/RAG)',
                destruction_reason varchar(255) NOT NULL,
                destroyed_rows_count integer NOT NULL CHECK (destroyed_rows_count >= 0),
                destroyed_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                retain_until timestamptz NOT NULL DEFAULT (pg_catalog.clock_timestamp() + interval '3 years'),
                commission_act_ref varchar(128)
            );

            CREATE INDEX IF NOT EXISTS ai_pii_erasure_journal_company_destroyed_idx
                ON ai.ai_pii_erasure_journal (company_id, destroyed_at DESC);
            SQL);

        // Clean any pre-existing policy names for idempotency
        foreach (['select', 'insert', 'update', 'delete', 'maint'] as $suffix) {
            $db->unprepared(sprintf('DROP POLICY IF EXISTS "ai_pii_map_%s" ON "ai"."ai_pii_map";', $suffix));
            $db->unprepared(sprintf('DROP POLICY IF EXISTS "ai_pii_erasure_%s" ON "ai"."ai_pii_erasure_journal";', $suffix));
        }
        foreach (['sel', 'ins', 'upd', 'del'] as $suffix) {
            $db->unprepared(sprintf('DROP POLICY IF EXISTS "ai_pii_map_company_%s_rls" ON "ai"."ai_pii_map";', $suffix));
        }
        foreach (['sel', 'ins'] as $suffix) {
            $db->unprepared(sprintf('DROP POLICY IF EXISTS "ai_pii_erasure_%s_rls" ON "ai"."ai_pii_erasure_journal";', $suffix));
        }

        // Strictly uncorrelated InitPlan predicate on flexcrm.active_company_id (`S08`, `CF-07`, `CF-08`)
        $companyScope = "company_id = (SELECT nullif(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)";

        // Base 4-command PERMISSIVE + maintenance RLS + grants via RlsPolicyBuilder on ai.ai_pii_map
        $rls->forTable('ai_pii_map', 'ai_pii_map')
            ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
            ->withMaintenanceRole('ai_gateway_maintenance')
            ->allowDelete(true)
            ->withCustomPredicates(
                select: $companyScope,
                insert: $companyScope,
                updateUsing: $companyScope,
                updateCheck: $companyScope,
                delete: $companyScope,
            )
            ->applyToTable();

        // Canonical 4 RESTRICTIVE defense-in-depth policies on ai.ai_pii_map (`03 §4.2`)
        $db->unprepared(<<<'SQL'
            CREATE POLICY ai_pii_map_company_sel_rls ON ai.ai_pii_map AS RESTRICTIVE FOR SELECT TO ai_gateway_runtime, ai_gateway_worker
                USING (company_id = (SELECT nullif(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid));
            CREATE POLICY ai_pii_map_company_ins_rls ON ai.ai_pii_map AS RESTRICTIVE FOR INSERT TO ai_gateway_runtime, ai_gateway_worker
                WITH CHECK (company_id = (SELECT nullif(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid));
            CREATE POLICY ai_pii_map_company_upd_rls ON ai.ai_pii_map AS RESTRICTIVE FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker
                USING (company_id = (SELECT nullif(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid))
                WITH CHECK (company_id = (SELECT nullif(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid));
            CREATE POLICY ai_pii_map_company_del_rls ON ai.ai_pii_map AS RESTRICTIVE FOR DELETE TO ai_gateway_runtime, ai_gateway_worker
                USING (company_id = (SELECT nullif(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid));

            GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE ai.ai_pii_map TO ai_gateway_runtime, ai_gateway_worker;
            GRANT SELECT ON TABLE ai.ai_pii_map TO flexcrm_archiver, flexcrm_replicator;
            SQL);

        // Append-only WORM RLS + SELECT/INSERT-only grants on ai.ai_pii_erasure_journal (Order No. 179)
        $rls->forTable('ai_pii_erasure_journal', 'ai_pii_erasure')
            ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
            ->withMaintenanceRole('ai_gateway_maintenance')
            ->appendOnlyWorm()
            ->withCustomPredicates(
                select: $companyScope,
                insert: $companyScope,
                updateUsing: $companyScope,
                updateCheck: $companyScope,
                delete: $companyScope,
            )
            ->applyToTable();

        // Canonical 2 RESTRICTIVE defense-in-depth policies on ai.ai_pii_erasure_journal (`03 §4.2`)
        $db->unprepared(<<<'SQL'
            CREATE POLICY ai_pii_erasure_sel_rls ON ai.ai_pii_erasure_journal AS RESTRICTIVE FOR SELECT TO ai_gateway_runtime, ai_gateway_worker
                USING (company_id = (SELECT nullif(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid));
            CREATE POLICY ai_pii_erasure_ins_rls ON ai.ai_pii_erasure_journal AS RESTRICTIVE FOR INSERT TO ai_gateway_runtime, ai_gateway_worker
                WITH CHECK (company_id = (SELECT nullif(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid));

            REVOKE UPDATE, DELETE, TRUNCATE ON TABLE ai.ai_pii_erasure_journal FROM ai_gateway_runtime, ai_gateway_worker;
            GRANT SELECT, INSERT ON TABLE ai.ai_pii_erasure_journal TO ai_gateway_runtime, ai_gateway_worker;
            GRANT SELECT ON TABLE ai.ai_pii_erasure_journal TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS ai.ai_pii_erasure_journal;
            DROP INDEX IF EXISTS ai.ai_pii_map_expires_at_idx;
            DROP INDEX IF EXISTS ai.ai_pii_map_subject_idx;
            SQL);
    }
};
