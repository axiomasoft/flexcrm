<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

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
        return 'ai_pxm';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = $this->enter();
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION ai_pxm.claim_send_locked_v1(
                p_route_key text, p_target_key text, p_operation_key text, p_idempotency_key varchar(96),
                p_payload_sha256 char(64), p_ttl_ms int
            ) RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, ai_pxm, pg_temp
            SET lock_timeout = '1ms'
            AS $claim$
            DECLARE
                account_id uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                active_company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
                tenant text := account_id::text || ':' || active_company::text;
                signature_digest text := NULLIF(current_setting('flexcrm.construction_signature_sha256', true), '');
                operation uuid := p_operation_key::uuid;
                provider_host text;
                endpoint uuid;
                route uuid;
                target uuid;
                profile uuid;
                demand uuid;
                permit uuid;
                attempt uuid := gen_random_uuid();
                now_at timestamptz := clock_timestamp();
                expires timestamptz;
                rate_interval bigint;
                budget pxm_budgets%ROWTYPE;
                budget_key text := 'construction:' || p_route_key;
                circuits text[];
            BEGIN
                provider_host := CASE p_route_key
                    WHEN 'gge_ecpe' THEN 'ecpe.gge.ru'
                    WHEN 'diadoc' THEN 'diadoc-api.kontur.ru'
                    WHEN 'sbis' THEN 'online.sbis.ru'
                    WHEN 'eis_44fz' THEN 'zakupki.gov.ru'
                END;
                IF tenant IS NULL OR provider_host IS NULL OR p_target_key IS DISTINCT FROM p_route_key
                    OR operation IS NULL OR p_payload_sha256 IS NULL OR p_payload_sha256 !~ '^[0-9a-f]{64}$'
                    OR p_idempotency_key IS NULL OR p_idempotency_key !~ '^at1:[A-Za-z0-9_-]{8,92}$'
                    OR signature_digest IS NULL OR signature_digest !~ '^[0-9a-f]{64}$'
                    OR p_ttl_ms IS NULL OR p_ttl_ms NOT BETWEEN 1 AND 30000 THEN
                    RAISE EXCEPTION 'Invalid Construction claim' USING ERRCODE = '22023';
                END IF;
                PERFORM 1 FROM ai.ai_hitl_approval_overlays a
                    JOIN ai_agt.confirmation_proofs cp ON cp.tenant_id = a.company_id::text
                        AND cp.id = a.agentools_preview_id
                    WHERE a.company_id = active_company AND a.at1_idempotency_key = p_idempotency_key
                        AND a.target_entity_type = 'cns_external_submission' AND a.target_entity_id = operation::text
                        AND a.tool_canonical_name = 'construction.submit_external_package'
                        AND a.required_domain_capability = 'cns.external.submit' AND a.preview_protocol = 'agentools'
                        AND a.status = 'dispatching' AND a.proof_digest IS NOT NULL
                        AND a.approver_actor_id::text = NULLIF(current_setting('flexcrm.actor_id', true), '')
                        AND a.approver_active_role_id::text = NULLIF(current_setting('flexcrm.active_role_id', true), '')
                        AND a.expires_at > now_at AND cp.expires_at > now_at
                        AND a.args_fingerprint = 'sha-256:' || encode(sha256(convert_to(
                            format('[%s,%s,%s,%s,%s,{"payload_sha256":"%s","signature_sha256":"%s","submission_id":"%s"}]',
                                to_json(a.tool_canonical_name), to_json(a.contract_hash), to_json(a.company_id),
                                to_json(a.initiator_actor_id), to_json(a.initiator_active_role_id),
                                p_payload_sha256, signature_digest, operation), 'UTF8')), 'hex')
                    FOR SHARE OF a NOWAIT;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Construction confirmation unavailable' USING ERRCODE = '42501';
                END IF;
                -- Seed per company because the P7.1 catalog is protected by forced tenant RLS.
                -- Transaction-scoped nonblocking fencing also serializes catalog bootstrap and budget charging.
                IF NOT pg_try_advisory_xact_lock(hashtextextended('flexcrm:construction:' || tenant || ':' || p_route_key, 0)) THEN
                    RAISE EXCEPTION 'Construction claim busy' USING ERRCODE = '55P03';
                END IF;
                SELECT id, endpoint_id INTO route, endpoint
                    FROM pxm_routes WHERE tenant_key = tenant AND route_key = p_route_key;
                IF route IS NULL THEN
                    INSERT INTO pxm_endpoints (tenant_key, protocol, host, port)
                        VALUES (tenant, 'https', 'gost-egress-gateway.internal', 443) RETURNING id INTO endpoint;
                    INSERT INTO pxm_routes (tenant_key, route_key, kind, endpoint_id, egress_key)
                        VALUES (tenant, p_route_key, 'proxy', endpoint, 'construction_gost') RETURNING id INTO route;
                END IF;
                INSERT INTO pxm_targets (tenant_key, target_key, canonical_origin, destination_policy_key)
                    VALUES (tenant, p_target_key, 'https://' || provider_host || ':443', 'construction')
                    ON CONFLICT (tenant_key, target_key) DO NOTHING;
                INSERT INTO pxm_route_profiles (tenant_key, profile_key, strategy_key)
                    VALUES (tenant, budget_key, 'priority') ON CONFLICT (tenant_key, profile_key) DO NOTHING;
                SELECT id INTO STRICT target FROM pxm_targets
                    WHERE tenant_key = tenant AND target_key = p_target_key AND retired_at IS NULL
                        AND canonical_origin = 'https://' || provider_host || ':443' FOR SHARE NOWAIT;
                SELECT id INTO STRICT profile FROM pxm_route_profiles
                    WHERE tenant_key = tenant AND profile_key = budget_key AND retired_at IS NULL FOR SHARE NOWAIT;
                PERFORM 1 FROM pxm_routes r JOIN pxm_endpoints e ON e.tenant_key = r.tenant_key AND e.id = r.endpoint_id
                    WHERE r.tenant_key = tenant AND r.id = route AND r.enabled AND r.retired_at IS NULL
                        AND e.retired_at IS NULL AND e.protocol = 'https' AND e.host = 'gost-egress-gateway.internal'
                        AND e.port = 443 AND e.credential_ref IS NULL FOR SHARE OF r, e NOWAIT;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Construction route disabled' USING ERRCODE = 'P9601';
                END IF;
                INSERT INTO pxm_route_profile_members (tenant_key, profile_id, route_id, position)
                    VALUES (tenant, profile, route, 0) ON CONFLICT DO NOTHING;
                INSERT INTO pxm_route_health (tenant_key, route_id) VALUES (tenant, route) ON CONFLICT DO NOTHING;
                INSERT INTO pxm_target_health (tenant_key, target_id) VALUES (tenant, target) ON CONFLICT DO NOTHING;
                INSERT INTO pxm_profile_health (tenant_key, profile_id) VALUES (tenant, profile) ON CONFLICT DO NOTHING;
                INSERT INTO pxm_route_target_health (tenant_key, route_id, target_id)
                    VALUES (tenant, route, target) ON CONFLICT DO NOTHING;
                circuits := ARRAY[
                    (SELECT state FROM pxm_route_health WHERE tenant_key = tenant AND route_id = route FOR SHARE NOWAIT),
                    (SELECT state FROM pxm_target_health WHERE tenant_key = tenant AND target_id = target FOR SHARE NOWAIT),
                    (SELECT state FROM pxm_profile_health WHERE tenant_key = tenant AND profile_id = profile FOR SHARE NOWAIT),
                    (SELECT state FROM pxm_route_target_health WHERE tenant_key = tenant AND route_id = route AND target_id = target FOR SHARE NOWAIT)
                ];
                IF NOT COALESCE(circuits <@ ARRAY['closed', 'unknown'], false) THEN
                    RAISE EXCEPTION 'Construction circuit admits no ordinary sends' USING ERRCODE = 'P9601';
                END IF;
                IF EXISTS (SELECT 1 FROM pxm_operations WHERE id = operation AND tenant_key = tenant)
                    OR EXISTS (SELECT 1 FROM pxm_operations WHERE tenant_key = tenant AND owner_type = 'construction_submission'
                        AND owner_token = p_idempotency_key) THEN
                    RAISE EXCEPTION 'Construction claim already used' USING ERRCODE = '23505';
                END IF;
                rate_interval := CASE WHEN p_route_key = 'sbis' THEN 6000000 ELSE 1000000 END;
                INSERT INTO pxm_budgets (tenant_key, scope_key, emission_interval_us, burst, max_inflight, mandatory)
                    VALUES (tenant, budget_key, rate_interval, 3, 3, true) ON CONFLICT (tenant_key, scope_key) DO NOTHING;
                SELECT * INTO STRICT budget FROM pxm_budgets WHERE tenant_key = tenant AND scope_key = budget_key FOR UPDATE NOWAIT;
                now_at := clock_timestamp();
                IF NOT budget.mandatory OR budget.cooldown_until > now_at OR greatest(budget.tat, budget.send_tat) >
                    now_at + budget.emission_interval_us * (budget.burst - 1) * interval '1 microsecond'
                    OR (SELECT count(*) FROM pxm_permits
                        WHERE tenant_key = tenant AND route_id = route AND state = 'authorized' AND expires_at > now_at) >= budget.max_inflight THEN
                    RAISE EXCEPTION 'Construction budget exhausted' USING ERRCODE = 'P9602';
                END IF;
                UPDATE pxm_budgets SET
                    tat = greatest(tat, now_at) + budget.emission_interval_us * interval '1 microsecond',
                    send_tat = greatest(send_tat, now_at) + budget.emission_interval_us * interval '1 microsecond'
                    WHERE tenant_key = tenant AND id = budget.id;
                expires := now_at + p_ttl_ms * interval '1 millisecond';
                INSERT INTO pxm_operations (id, tenant_key, profile_id, target_id, owner_type, owner_id, owner_token,
                    owner_generation, deadline, max_physical_attempts, authorized_attempts, intent_hash)
                    VALUES (operation, tenant, profile, target, 'construction_submission', operation::text,
                        p_idempotency_key, 1, expires, 1, 1,
                        encode(sha256(convert_to(p_payload_sha256 || ':' || signature_digest, 'UTF8')), 'hex'));
                INSERT INTO pxm_demands (tenant_key, operation_id, profile_id, target_id, purpose, state, cost, deadline)
                    VALUES (tenant, operation, profile, target, 'normal', 'admitted', 1, expires) RETURNING id INTO demand;
                INSERT INTO pxm_permits (tenant_key, operation_id, demand_id, route_id, target_id, physical_attempt_id,
                    wire_fingerprint, state, cost, not_before, expires_at, authorized_at, claim_id)
                    VALUES (tenant, operation, demand, route, target, attempt, p_payload_sha256, 'authorized', 1,
                        now_at, expires, now_at, gen_random_uuid()) RETURNING id INTO permit;
                RETURN permit;
            END
            $claim$;
            CREATE UNIQUE INDEX pxm_construction_owner_replay ON ai_pxm.pxm_operations (tenant_key, owner_token)
                WHERE owner_type = 'construction_submission';
            REVOKE ALL ON FUNCTION ai_pxm.claim_send_locked_v1(text,text,text,varchar,char,int) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION ai_pxm.claim_send_locked_v1(text,text,text,varchar,char,int)
                TO crm_core_runtime, crm_core_worker, ai_gateway_runtime, ai_gateway_worker;
            GRANT USAGE ON SCHEMA ai_pxm TO crm_core_runtime, crm_core_worker;
            RESET ROLE;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $this->enter()->unprepared(<<<'SQL'
            DROP FUNCTION ai_pxm.claim_send_locked_v1(text,text,text,varchar,char,int);
            DROP INDEX ai_pxm.pxm_construction_owner_replay;
            REVOKE USAGE ON SCHEMA ai_pxm FROM crm_core_runtime, crm_core_worker;
            RESET ROLE;
            SQL);
    }

    private function enter(): Connection
    {
        $db = DB::connection($this->getConnection());
        $databasePattern = '^(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)$';
        if (config('packman.schema.auto_load_migrations') !== false
            || (!$db->pretending() && ($db->transactionLevel() !== 1 || $db->scalar(<<<'SQL'
                SELECT current_database() ~ ? AND current_database() = ? AND session_user = 'ai_gateway_migrator'
                    AND current_setting('server_version_num')::int / 10000 = 19
                    AND to_regclass('public.tenant_binding') IS NOT NULL
                SQL, [$databasePattern, $db->getDatabaseName()], false) !== true))) {
            throw new RuntimeException('Construction claims require a PG 19 AI tenant migration transaction.');
        }
        $db->unprepared("SET LOCAL ROLE ai_gateway_owner; SET LOCAL search_path = ai_pxm, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        return $db;
    }
};
