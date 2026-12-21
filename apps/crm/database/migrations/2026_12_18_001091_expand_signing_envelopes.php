<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'crm'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'crm_core_owner'; }
    protected function targetSchema(): string { return 'workflows'; }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{16,32}|acc_[0-9a-f]{16}_sim_[0-9a-f]{8}|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE workflows.signing_profiles (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                legal_entity_ref uuid NOT NULL,
                provider text NOT NULL CHECK (provider ~ '^[a-z][a-z0-9_.-]{1,63}$'),
                provider_scope_key text NOT NULL CHECK (length(provider_scope_key) BETWEEN 1 AND 128),
                profile_version integer NOT NULL CHECK (profile_version > 0),
                config_ref uuid NOT NULL,
                valid_from timestamptz NOT NULL,
                retired_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, id, provider_scope_key),
                UNIQUE (company_id, legal_entity_ref, provider, profile_version),
                CHECK (retired_at IS NULL OR retired_at >= valid_from)
            );
            CREATE INDEX signing_profiles_active_idx
                ON workflows.signing_profiles (company_id, legal_entity_ref, provider, valid_from DESC, id DESC)
                WHERE retired_at IS NULL;

            CREATE TABLE workflows.signing_envelopes (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                instance_id uuid NOT NULL,
                route_version integer NOT NULL CHECK (route_version > 0),
                legal_entity_ref uuid NOT NULL,
                subject_type text NOT NULL CHECK (subject_type IN ('personnel_case', 'contract')),
                subject_id uuid NOT NULL,
                node_id uuid NOT NULL,
                revision_kind text NOT NULL CHECK (revision_kind IN ('file', 'document')),
                revision_id uuid NOT NULL,
                digest bytea NOT NULL CHECK (octet_length(digest) = 32),
                supersedes_id uuid,
                registration_scope_id uuid,
                registration_series text,
                registration_year smallint,
                registration_no bigint,
                issued_at timestamptz,
                state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft','ready','pending','complete','refused','expired','cancelled')),
                operation_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, instance_id, id),
                UNIQUE (company_id, instance_id, subject_type, subject_id, id),
                UNIQUE (company_id, instance_id, subject_type, subject_id, legal_entity_ref, id),
                UNIQUE (company_id, supersedes_id),
                UNIQUE (company_id, operation_id),
                FOREIGN KEY (company_id, instance_id) REFERENCES workflows.instances(company_id, id),
                FOREIGN KEY (company_id, instance_id, subject_type, subject_id, legal_entity_ref, supersedes_id)
                    REFERENCES workflows.signing_envelopes(company_id, instance_id, subject_type, subject_id, legal_entity_ref, id),
                CHECK (id IS DISTINCT FROM supersedes_id),
                CHECK (num_nonnulls(registration_scope_id, registration_series, registration_year, registration_no, issued_at) IN (0, 5)),
                CHECK (registration_series IS NULL OR registration_series ~ '^[A-Z0-9_-]{1,32}$'),
                CHECK (registration_year BETWEEN 1990 AND 2200),
                CHECK (registration_no > 0),
                CHECK (registration_scope_id IS NULL OR registration_scope_id = legal_entity_ref)
            );
            CREATE UNIQUE INDEX signing_envelopes_registration_idx
                ON workflows.signing_envelopes (company_id, registration_scope_id, registration_series, registration_year, registration_no)
                WHERE registration_no IS NOT NULL;
            CREATE INDEX signing_envelopes_subject_idx
                ON workflows.signing_envelopes (company_id, subject_type, subject_id, created_at DESC, id DESC);
            CREATE INDEX signing_envelopes_register_chrono_idx
                ON workflows.signing_envelopes (company_id, issued_at DESC, id DESC)
                WHERE issued_at IS NOT NULL;
            CREATE INDEX signing_envelopes_register_idx
                ON workflows.signing_envelopes (company_id, state, issued_at DESC, id DESC)
                WHERE issued_at IS NOT NULL;

            CREATE FUNCTION workflows.keep_signing_legal_entity_v1() RETURNS trigger
            LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, workflows, pg_temp
            AS $identity$
            BEGIN
                IF OLD.legal_entity_ref IS DISTINCT FROM NEW.legal_entity_ref THEN
                    RAISE EXCEPTION 'signing_legal_entity_is_immutable' USING ERRCODE = '23514';
                END IF;
                IF OLD.issued_at IS NOT NULL AND
                    (OLD.registration_scope_id, OLD.registration_series, OLD.registration_year, OLD.registration_no, OLD.issued_at)
                        IS DISTINCT FROM
                    (NEW.registration_scope_id, NEW.registration_series, NEW.registration_year, NEW.registration_no, NEW.issued_at) THEN
                    RAISE EXCEPTION 'signing_registration_is_immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END
            $identity$;
            REVOKE ALL ON FUNCTION workflows.keep_signing_legal_entity_v1() FROM PUBLIC;
            CREATE TRIGGER signing_stable_legal_entity BEFORE UPDATE ON workflows.signing_envelopes
                FOR EACH ROW EXECUTE FUNCTION workflows.keep_signing_legal_entity_v1();

            CREATE TABLE workflows.signing_parties (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                envelope_id uuid NOT NULL,
                ordinal integer NOT NULL CHECK (ordinal > 0),
                identity_ref uuid NOT NULL,
                authority_ref text NOT NULL CHECK (length(authority_ref) BETWEEN 1 AND 256),
                required boolean NOT NULL DEFAULT true,
                state text NOT NULL DEFAULT 'waiting' CHECK (state IN ('waiting','ready','confirmed','refused','expired')),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, envelope_id, ordinal, identity_ref),
                FOREIGN KEY (company_id, envelope_id) REFERENCES workflows.signing_envelopes(company_id, id)
            );
            CREATE INDEX signing_parties_inbox_idx
                ON workflows.signing_parties (company_id, identity_ref, state, id);

            -- Row-Level Security and least-privilege grants for signing_profiles
            ALTER TABLE workflows.signing_profiles ENABLE ROW LEVEL SECURITY;
            ALTER TABLE workflows.signing_profiles FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON workflows.signing_profiles FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE ON workflows.signing_profiles TO crm_core_worker;
            GRANT SELECT (company_id, id, legal_entity_ref, provider, provider_scope_key, profile_version, valid_from, retired_at, created_at)
                ON workflows.signing_profiles TO crm_core_runtime;
            GRANT INSERT (company_id, id, legal_entity_ref, provider, provider_scope_key, profile_version, config_ref, valid_from)
                ON workflows.signing_profiles TO crm_core_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON workflows.signing_profiles TO crm_core_maintenance;

            CREATE POLICY local_select ON workflows.signing_profiles
                FOR SELECT TO crm_core_worker USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_insert ON workflows.signing_profiles
                FOR INSERT TO crm_core_worker WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_update ON workflows.signing_profiles
                FOR UPDATE TO crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY http_read ON workflows.signing_profiles
                FOR SELECT TO crm_core_runtime USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                );
            CREATE POLICY http_insert ON workflows.signing_profiles
                FOR INSERT TO crm_core_runtime WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND retired_at IS NULL
                );
            CREATE POLICY signing_profiles_system_select ON workflows.signing_profiles
                AS PERMISSIVE FOR SELECT TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_profiles_system_insert ON workflows.signing_profiles
                AS PERMISSIVE FOR INSERT TO crm_core_maintenance
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_profiles_system_update ON workflows.signing_profiles
                AS PERMISSIVE FOR UPDATE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_profiles_system_delete ON workflows.signing_profiles
                AS PERMISSIVE FOR DELETE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- Row-Level Security and least-privilege grants for signing_envelopes
            ALTER TABLE workflows.signing_envelopes ENABLE ROW LEVEL SECURITY;
            ALTER TABLE workflows.signing_envelopes FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON workflows.signing_envelopes FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE ON workflows.signing_envelopes TO crm_core_worker;
            GRANT SELECT ON workflows.signing_envelopes TO crm_core_runtime;
            GRANT INSERT (company_id, id, instance_id, route_version, legal_entity_ref, subject_type, subject_id, node_id, revision_kind, revision_id, digest, supersedes_id, operation_id)
                ON workflows.signing_envelopes TO crm_core_runtime;
            GRANT UPDATE (registration_scope_id, registration_series, registration_year, registration_no, issued_at, version, updated_at)
                ON workflows.signing_envelopes TO crm_core_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON workflows.signing_envelopes TO crm_core_maintenance;

            CREATE POLICY local_select ON workflows.signing_envelopes
                FOR SELECT TO crm_core_worker USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_insert ON workflows.signing_envelopes
                FOR INSERT TO crm_core_worker WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_update ON workflows.signing_envelopes
                FOR UPDATE TO crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY http_read ON workflows.signing_envelopes
                FOR SELECT TO crm_core_runtime USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                );
            CREATE POLICY http_insert ON workflows.signing_envelopes
                FOR INSERT TO crm_core_runtime WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND state = 'draft'
                    AND version = 1
                    AND issued_at IS NULL
                );
            CREATE POLICY http_register ON workflows.signing_envelopes
                FOR UPDATE TO crm_core_runtime
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND issued_at IS NULL
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND issued_at IS NOT NULL
                );
            CREATE POLICY signing_envelopes_system_select ON workflows.signing_envelopes
                AS PERMISSIVE FOR SELECT TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_envelopes_system_insert ON workflows.signing_envelopes
                AS PERMISSIVE FOR INSERT TO crm_core_maintenance
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_envelopes_system_update ON workflows.signing_envelopes
                AS PERMISSIVE FOR UPDATE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_envelopes_system_delete ON workflows.signing_envelopes
                AS PERMISSIVE FOR DELETE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

            -- Row-Level Security and least-privilege grants for signing_parties
            ALTER TABLE workflows.signing_parties ENABLE ROW LEVEL SECURITY;
            ALTER TABLE workflows.signing_parties FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON workflows.signing_parties FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE ON workflows.signing_parties TO crm_core_worker;
            GRANT SELECT ON workflows.signing_parties TO crm_core_runtime;
            GRANT INSERT (company_id, id, envelope_id, ordinal, identity_ref, authority_ref, required)
                ON workflows.signing_parties TO crm_core_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON workflows.signing_parties TO crm_core_maintenance;

            CREATE POLICY local_select ON workflows.signing_parties
                FOR SELECT TO crm_core_worker USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_insert ON workflows.signing_parties
                FOR INSERT TO crm_core_worker WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY local_update ON workflows.signing_parties
                FOR UPDATE TO crm_core_worker
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                )
                WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                );
            CREATE POLICY http_read ON workflows.signing_parties
                FOR SELECT TO crm_core_runtime USING (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                );
            CREATE POLICY http_insert ON workflows.signing_parties
                FOR INSERT TO crm_core_runtime WITH CHECK (
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT COALESCE(
                        NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                        NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                    )::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND state = 'waiting'
                    AND version = 1
                    AND EXISTS (
                        SELECT FROM workflows.signing_envelopes e
                        WHERE e.company_id = signing_parties.company_id
                          AND e.id = signing_parties.envelope_id
                          AND e.state = 'draft'
                    )
                );
            CREATE POLICY signing_parties_system_select ON workflows.signing_parties
                AS PERMISSIVE FOR SELECT TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_parties_system_insert ON workflows.signing_parties
                AS PERMISSIVE FOR INSERT TO crm_core_maintenance
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_parties_system_update ON workflows.signing_parties
                AS PERMISSIVE FOR UPDATE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY signing_parties_system_delete ON workflows.signing_parties
                AS PERMISSIVE FOR DELETE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Disable new signing entry points and retain signing profiles, envelopes, and parties during application rollback.');
    }
};
