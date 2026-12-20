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
    protected function targetSchema(): string { return 'tasks'; }
    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{16,32}|acc_[0-9a-f]{16}_sim_[0-9a-f]{8}|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            AND EXISTS (SELECT FROM tasks.result_attempts a WHERE a.company_id = result_files.company_id AND a.id = result_files.attempt_id)
            SQL;
        $db->unprepared(<<<SQL
            CREATE TABLE tasks.result_files (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                attempt_id uuid NOT NULL,
                node_id uuid NOT NULL,
                revision_kind text NOT NULL CHECK (revision_kind IN ('file', 'document')),
                revision_id uuid NOT NULL,
                ordinal integer NOT NULL CHECK (ordinal > 0),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, attempt_id, ordinal),
                UNIQUE (company_id, attempt_id, node_id, revision_kind, revision_id),
                FOREIGN KEY (company_id, attempt_id) REFERENCES tasks.result_attempts(company_id, id)
            );
            CREATE INDEX result_files_revision_idx ON tasks.result_files (company_id, node_id, revision_kind, revision_id);
            ALTER TABLE tasks.result_files ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.result_files FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.result_files FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT ON tasks.result_files TO crm_core_runtime;
            CREATE POLICY local_select ON tasks.result_files FOR SELECT TO crm_core_runtime USING ($scope);
            CREATE POLICY local_insert ON tasks.result_files FOR INSERT TO crm_core_runtime WITH CHECK (
                $scope AND EXISTS (SELECT FROM tasks.result_attempts a WHERE a.company_id = result_files.company_id AND a.id = result_files.attempt_id
                    AND a.submitted_by = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                    AND a.decision = 'pending' AND a.xmin = pg_catalog.pg_current_xact_id()::xid)
            );
            ALTER TABLE tasks.result_attempts DROP CONSTRAINT result_attempts_inline_xor;
            ALTER TABLE tasks.result_attempts ADD CONSTRAINT result_attempts_inline_max_one
                CHECK (num_nonnulls(result_text, result_url) <= 1);
            CREATE FUNCTION tasks.check_result_attempt_content_v1() RETURNS trigger
            LANGUAGE plpgsql SECURITY INVOKER
            SET search_path = pg_catalog, tasks, pg_temp
            AS \$content\$
            DECLARE
                v_company uuid := NEW.company_id;
                v_attempt uuid;
                v_alternatives integer;
            BEGIN
                IF TG_TABLE_NAME = 'result_attempts' THEN v_attempt := NEW.id;
                ELSE v_attempt := NEW.attempt_id;
                END IF;
                SELECT num_nonnulls(a.result_text, a.result_url)::integer + (EXISTS (
                    SELECT FROM tasks.result_files f WHERE f.company_id = v_company AND f.attempt_id = v_attempt
                ))::integer INTO v_alternatives
                FROM tasks.result_attempts a WHERE a.company_id = v_company AND a.id = v_attempt;
                IF v_alternatives IS DISTINCT FROM 1 THEN
                    RAISE EXCEPTION 'Exactly one task result format is required' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END
            \$content\$;
            REVOKE ALL ON FUNCTION tasks.check_result_attempt_content_v1() FROM PUBLIC;
            CREATE CONSTRAINT TRIGGER result_attempts_content_check
                AFTER INSERT OR UPDATE ON tasks.result_attempts DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION tasks.check_result_attempt_content_v1();
            CREATE CONSTRAINT TRIGGER result_files_content_check
                AFTER INSERT ON tasks.result_files DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION tasks.check_result_attempt_content_v1();
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Disable extended submission and retain task result history during application rollback.');
    }
};
