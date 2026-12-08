<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'feed'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'feed_owner'; }
    protected function targetSchema(): string { return 'integration'; }
    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE integration.idempotency_keys (
                account_id uuid NOT NULL,
                actor_id uuid NOT NULL,
                idempotency_key text NOT NULL CHECK (idempotency_key ~ '^[A-Za-z0-9._:-]{1,255}$'),
                operation_id text NOT NULL,
                company_id uuid NOT NULL,
                role_id uuid NOT NULL,
                principal_id uuid NOT NULL,
                request_sha256 bytea NOT NULL CHECK (octet_length(request_sha256) = 32),
                response_status smallint NOT NULL CHECK (response_status BETWEEN 200 AND 299),
                response_body jsonb NOT NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                expires_at timestamptz NOT NULL,
                PRIMARY KEY (account_id, actor_id, idempotency_key)
            );
            CREATE INDEX idempotency_keys_expiry ON integration.idempotency_keys (expires_at);
            ALTER TABLE integration.idempotency_keys ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.idempotency_keys FORCE ROW LEVEL SECURITY;
            CREATE POLICY operation_actor ON integration.idempotency_keys FOR ALL TO feed_owner
                USING (account_id = (SELECT nullif(current_setting('flexcrm.account_id', true), '')::uuid)
                   AND actor_id = (SELECT nullif(current_setting('flexcrm.actor_id', true), '')::uuid));
            CREATE POLICY expired_receipts ON integration.idempotency_keys FOR ALL TO feed_maintenance
                USING (expires_at <= statement_timestamp()) WITH CHECK (false);
            REVOKE ALL ON integration.idempotency_keys FROM PUBLIC, crm_core_runtime, crm_core_worker, feed_runtime, feed_worker, feed_maintenance;
            GRANT SELECT (expires_at), DELETE ON integration.idempotency_keys TO feed_maintenance;

            CREATE FUNCTION integration.fence_operation_v1(p_operation text, p_key text, p_digest bytea, p_principal uuid)
            RETURNS TABLE(outcome text, status smallint, body jsonb)
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, integration, pg_temp AS $$
            DECLARE
                account uuid := nullif(current_setting('flexcrm.account_id', true), '')::uuid;
                actor uuid := nullif(current_setting('flexcrm.actor_id', true), '')::uuid;
                company uuid := nullif(current_setting('flexcrm.company_id', true), '')::uuid;
                active_role uuid := nullif(current_setting('flexcrm.active_role_id', true), '')::uuid;
                receipt integration.idempotency_keys%ROWTYPE;
            BEGIN
                IF account IS NULL OR actor IS NULL OR company IS NULL OR active_role IS NULL OR p_principal IS NULL THEN
                    RAISE EXCEPTION 'Verified operation scope required' USING ERRCODE = '42501';
                END IF;
                IF p_key IS NULL OR p_key !~ '^[A-Za-z0-9._:-]{1,255}$' OR p_digest IS NULL OR octet_length(p_digest) <> 32
                    OR p_operation IS NULL OR p_operation = '' THEN
                    RAISE EXCEPTION 'Invalid operation receipt' USING ERRCODE = '22023';
                END IF;
                IF NOT pg_try_advisory_xact_lock(hashtextextended(account::text || '/' || actor::text || '/' || p_key, 0)) THEN
                    RETURN QUERY SELECT 'busy'::text, NULL::smallint, NULL::jsonb;
                    RETURN;
                END IF;
                SELECT * INTO receipt FROM integration.idempotency_keys r
                    WHERE r.account_id = account AND r.actor_id = actor AND r.idempotency_key = p_key AND r.expires_at > clock_timestamp();
                IF NOT FOUND THEN
                    RETURN QUERY SELECT 'fresh'::text, NULL::smallint, NULL::jsonb;
                ELSIF (receipt.operation_id, receipt.company_id, receipt.role_id, receipt.principal_id, receipt.request_sha256)
                    IS DISTINCT FROM (p_operation, company, active_role, p_principal, p_digest) THEN
                    RETURN QUERY SELECT 'mismatch'::text, NULL::smallint, NULL::jsonb;
                ELSE
                    RETURN QUERY SELECT 'replay'::text, receipt.response_status, receipt.response_body;
                END IF;
            END $$;

            CREATE FUNCTION integration.store_operation_v1(p_operation text, p_key text, p_digest bytea, p_principal uuid, p_status smallint, p_body jsonb)
            RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, integration, pg_temp AS $$
            BEGIN
                IF (SELECT outcome FROM integration.fence_operation_v1(p_operation, p_key, p_digest, p_principal)) <> 'fresh' THEN
                    RAISE EXCEPTION 'Operation receipt already claimed' USING ERRCODE = '40001';
                END IF;
                INSERT INTO integration.idempotency_keys AS r
                    (account_id, actor_id, idempotency_key, operation_id, company_id, role_id, principal_id, request_sha256, response_status, response_body, expires_at)
                VALUES (current_setting('flexcrm.account_id')::uuid, current_setting('flexcrm.actor_id')::uuid,
                    p_key, p_operation, current_setting('flexcrm.company_id')::uuid, current_setting('flexcrm.active_role_id')::uuid,
                    p_principal, p_digest, p_status, p_body, clock_timestamp() + interval '24 hours')
                ON CONFLICT (account_id, actor_id, idempotency_key) DO UPDATE SET
                    (operation_id, company_id, role_id, principal_id, request_sha256, response_status, response_body, created_at, expires_at) =
                    (EXCLUDED.operation_id, EXCLUDED.company_id, EXCLUDED.role_id, EXCLUDED.principal_id, EXCLUDED.request_sha256,
                        EXCLUDED.response_status, EXCLUDED.response_body, EXCLUDED.created_at, EXCLUDED.expires_at)
                WHERE r.expires_at <= clock_timestamp();
                IF NOT FOUND THEN RAISE EXCEPTION 'Unexpired operation receipt' USING ERRCODE = '40001'; END IF;
            END $$;
            REVOKE ALL ON FUNCTION integration.fence_operation_v1(text,text,bytea,uuid), integration.store_operation_v1(text,text,bytea,uuid,smallint,jsonb) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION integration.fence_operation_v1(text,text,bytea,uuid), integration.store_operation_v1(text,text,bytea,uuid,smallint,jsonb) TO crm_core_runtime;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Operation receipts must survive application rollback for their replay window.');
    }
};
