<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E6.3 — Creates `access.entity_field_search_index` for anti-oracle Full-Text Search (Contour 3)
 * with composite `btree_gin` index on `(company_id, entity_type, field_key, search_tsv)` and
 * 4 command-specific InitPlan RLS policies (`ENABLE + FORCE ROW LEVEL SECURITY`, `S08`, `ADR-N19`).
 *
 * Also ensures `access.verify_epoch_fence_v1` executes safely inside short read-only `Tx1` export
 * page transactions (`SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY`) while preserving
 * `FOR SHARE` row locking on read-write transactions (`S07`, `S11`).
 */
return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'access';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared('SET LOCAL search_path = pg_catalog, access, ext, pg_temp');

        $db->unprepared(<<<'SQL'
            GRANT USAGE ON SCHEMA access TO crm_core_runtime, crm_core_worker, crm_core_maintenance;

            CREATE TABLE IF NOT EXISTS access.entity_field_search_index (
                account_id  uuid        NOT NULL,
                company_id  uuid        NOT NULL,
                entity_type text        COLLATE "C" NOT NULL
                    CHECK (entity_type ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                entity_id   uuid        NOT NULL,
                field_key   text        COLLATE "C" NOT NULL
                    CHECK (field_key ~ '^[a-zA-Z_][a-zA-Z0-9_.-]{0,127}$'),
                search_tsv  tsvector    NOT NULL,
                updated_at  timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (account_id, company_id, entity_type, entity_id, field_key)
            );

            DO $$
            DECLARE
                v_has_btree_gin boolean;
                v_ext_schema    text;
            BEGIN
                SELECT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_extension WHERE extname = 'btree_gin'
                ) INTO v_has_btree_gin;

                IF NOT v_has_btree_gin THEN
                    BEGIN
                        CREATE SCHEMA IF NOT EXISTS ext;
                        CREATE EXTENSION IF NOT EXISTS btree_gin WITH SCHEMA ext;
                        v_has_btree_gin := true;
                    EXCEPTION WHEN insufficient_privilege THEN
                        v_has_btree_gin := false;
                    END;
                END IF;

                IF v_has_btree_gin THEN
                    SELECT n.nspname
                      INTO v_ext_schema
                      FROM pg_catalog.pg_extension e
                      JOIN pg_catalog.pg_namespace n ON n.oid = e.extnamespace
                     WHERE e.extname = 'btree_gin';

                    IF v_ext_schema IS NOT NULL AND v_ext_schema <> 'ext' THEN
                        EXECUTE pg_catalog.format('SET LOCAL search_path = pg_catalog, access, %I, ext, pg_temp', v_ext_schema);
                    END IF;

                    EXECUTE 'CREATE INDEX IF NOT EXISTS access_entity_field_search_tsv_gin_idx
                             ON access.entity_field_search_index
                             USING gin (company_id, entity_type, field_key, search_tsv)';
                ELSE
                    EXECUTE 'CREATE INDEX IF NOT EXISTS access_entity_field_search_tsv_gin_idx
                             ON access.entity_field_search_index
                             USING gin (search_tsv)';
                    EXECUTE 'CREATE INDEX IF NOT EXISTS access_entity_field_search_lookup_btree_idx
                             ON access.entity_field_search_index (company_id, entity_type, field_key, entity_id)';
                END IF;
            END $$;
            SQL);

        $accountExpr = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $activeCompanyExpr = RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id');
        $visibleCompaniesExpr = <<<'SQL'
            (SELECT COALESCE(
                CASE
                    WHEN pg_catalog.left(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), 1) = '{'
                        THEN NULLIF(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), '')::uuid[]
                    ELSE pg_catalog.string_to_array(NULLIF(pg_catalog.btrim(pg_catalog.current_setting('flexcrm.visible_company_ids', true)), ''), ',')::uuid[]
                END,
                ARRAY[]::uuid[]
            ))
            SQL;

        $predicate = sprintf(
            '("account_id" = %s AND ("company_id" = ANY(%s::uuid[]) OR "company_id" = %s))',
            $accountExpr,
            $visibleCompaniesExpr,
            $activeCompanyExpr,
        );

        $rls->forTable('entity_field_search_index')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->withCustomPredicates(
                select: $predicate,
                insert: $predicate,
                updateUsing: $predicate,
                updateCheck: $predicate,
                delete: $predicate,
            )
            ->applyToTable();

        $db->statement('GRANT SELECT ON TABLE access.entity_field_search_index TO flexcrm_archiver, flexcrm_replicator');

        $this->ensureReadOnlyCompatibleEpochFenceFunctions($db);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->statement('DROP TABLE IF EXISTS access.entity_field_search_index');
    }

    private function ensureReadOnlyCompatibleEpochFenceFunctions(ConnectionInterface $db): void
    {
        $hasEpochTables = $db->selectOne(
            "SELECT pg_catalog.to_regclass('access.acc_account_epochs') IS NOT NULL AND pg_catalog.to_regclass('access.acc_subject_epochs') IS NOT NULL AS ok",
            [],
            false,
        );

        if ($hasEpochTables === null || !(bool) ($hasEpochTables->ok ?? false)) {
            return;
        }

        $db->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION access.verify_epoch_fence_v1(
                p_account_id     uuid,
                p_company_id     uuid,
                p_actor_id       uuid,
                p_active_role_id uuid,
                p_rev_epoch      bigint,
                p_policy_epoch   bigint,
                p_role_epoch     bigint,
                p_app_seat_epoch bigint
            ) RETURNS TABLE (
                matched         boolean,
                actual_rev      bigint,
                actual_policy   bigint,
                actual_role     bigint,
                actual_app_seat bigint,
                actual_role_id  uuid
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, pg_temp
            AS $$
            DECLARE
                v_policy      bigint;
                v_rev         bigint;
                v_role        bigint;
                v_seat        bigint;
                v_active_role uuid;
                v_matched     boolean;
                v_is_ro       boolean := (pg_catalog.current_setting('transaction_read_only', true) = 'on');
            BEGIN
                IF v_is_ro THEN
                    SELECT ae.policy_epoch
                      INTO v_policy
                      FROM access.acc_account_epochs ae
                     WHERE ae.account_id = p_account_id;

                    SELECT se.rev_epoch, se.role_epoch, se.app_seat_epoch
                      INTO v_rev, v_role, v_seat
                      FROM access.acc_subject_epochs se
                     WHERE se.account_id = p_account_id
                       AND se.actor_id = p_actor_id;
                ELSE
                    SELECT ae.policy_epoch
                      INTO v_policy
                      FROM access.acc_account_epochs ae
                     WHERE ae.account_id = p_account_id
                       FOR SHARE;

                    SELECT se.rev_epoch, se.role_epoch, se.app_seat_epoch
                      INTO v_rev, v_role, v_seat
                      FROM access.acc_subject_epochs se
                     WHERE se.account_id = p_account_id
                       AND se.actor_id = p_actor_id
                       FOR SHARE;
                END IF;

                SELECT s.active_role_id
                  INTO v_active_role
                  FROM access.acc_active_role_sessions s
                 WHERE s.account_id = p_account_id
                   AND s.user_id = p_actor_id
                   AND (s.bound_company_id IS NULL OR s.bound_company_id = p_company_id)
                 ORDER BY s.updated_at DESC
                 LIMIT 1;

                IF v_policy IS NULL OR v_rev IS NULL OR v_role IS NULL OR v_seat IS NULL THEN
                    RETURN QUERY SELECT
                        false,
                        COALESCE(v_rev, 0::bigint),
                        COALESCE(v_policy, 0::bigint),
                        COALESCE(v_role, 0::bigint),
                        COALESCE(v_seat, 0::bigint),
                        v_active_role;
                    RETURN;
                END IF;

                v_matched := (
                    v_rev = p_rev_epoch
                    AND v_policy = p_policy_epoch
                    AND v_role = p_role_epoch
                    AND v_seat = p_app_seat_epoch
                    AND v_active_role IS NOT DISTINCT FROM p_active_role_id
                );

                RETURN QUERY SELECT
                    v_matched,
                    v_rev,
                    v_policy,
                    v_role,
                    v_seat,
                    v_active_role;
            END;
            $$;

            CREATE OR REPLACE FUNCTION access.verify_epoch_fence_v1(
                p_account_id              uuid,
                p_session_id              uuid,
                p_company_id              uuid,
                p_actor_id                uuid,
                p_active_role_id          uuid,
                p_expected_rev_epoch      bigint,
                p_expected_policy_epoch   bigint,
                p_expected_role_epoch     bigint,
                p_expected_app_seat_epoch bigint
            ) RETURNS TABLE (
                fence_ok              boolean,
                stale_dimension       varchar(32),
                actual_rev_epoch      bigint,
                actual_policy_epoch   bigint,
                actual_role_epoch     bigint,
                actual_app_seat_epoch bigint
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, access, pg_temp
            AS $$
            DECLARE
                v_policy      bigint;
                v_rev         bigint;
                v_role        bigint;
                v_seat        bigint;
                v_active_role uuid;
                v_is_ro       boolean := (pg_catalog.current_setting('transaction_read_only', true) = 'on');
            BEGIN
                IF v_is_ro THEN
                    SELECT ae.policy_epoch
                      INTO v_policy
                      FROM access.acc_account_epochs ae
                     WHERE ae.account_id = p_account_id;

                    SELECT se.rev_epoch, se.role_epoch, se.app_seat_epoch
                      INTO v_rev, v_role, v_seat
                      FROM access.acc_subject_epochs se
                     WHERE se.account_id = p_account_id
                       AND se.actor_id = p_actor_id;
                ELSE
                    SELECT ae.policy_epoch
                      INTO v_policy
                      FROM access.acc_account_epochs ae
                     WHERE ae.account_id = p_account_id
                       FOR SHARE;

                    SELECT se.rev_epoch, se.role_epoch, se.app_seat_epoch
                      INTO v_rev, v_role, v_seat
                      FROM access.acc_subject_epochs se
                     WHERE se.account_id = p_account_id
                       AND se.actor_id = p_actor_id
                       FOR SHARE;
                END IF;

                SELECT s.active_role_id
                  INTO v_active_role
                  FROM access.acc_active_role_sessions s
                 WHERE s.account_id = p_account_id
                   AND s.session_id = p_session_id
                   AND s.user_id = p_actor_id
                   AND (s.bound_company_id IS NULL OR s.bound_company_id = p_company_id)
                 LIMIT 1;

                IF v_policy IS NULL OR v_rev IS NULL OR v_role IS NULL OR v_seat IS NULL THEN
                    RETURN QUERY SELECT
                        false,
                        'missing_epoch_fence'::varchar(32),
                        COALESCE(v_rev, 0::bigint),
                        COALESCE(v_policy, 0::bigint),
                        COALESCE(v_role, 0::bigint),
                        COALESCE(v_seat, 0::bigint);
                    RETURN;
                END IF;

                IF v_rev <> p_expected_rev_epoch THEN
                    RETURN QUERY SELECT false, 'rev_epoch'::varchar(32), v_rev, v_policy, v_role, v_seat;
                ELSIF v_policy <> p_expected_policy_epoch THEN
                    RETURN QUERY SELECT false, 'policy_epoch'::varchar(32), v_rev, v_policy, v_role, v_seat;
                ELSIF v_role <> p_expected_role_epoch OR v_active_role IS DISTINCT FROM p_active_role_id THEN
                    RETURN QUERY SELECT false, 'role_epoch'::varchar(32), v_rev, v_policy, v_role, v_seat;
                ELSIF v_seat <> p_expected_app_seat_epoch THEN
                    RETURN QUERY SELECT false, 'app_seat_epoch'::varchar(32), v_rev, v_policy, v_role, v_seat;
                ELSE
                    RETURN QUERY SELECT true, NULL::varchar(32), v_rev, v_policy, v_role, v_seat;
                END IF;
            END;
            $$;

            REVOKE ALL ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) FROM PUBLIC;
            REVOKE ALL ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint)
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint)
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance;

            DO $$
            DECLARE
                v_role text;
            BEGIN
                FOREACH v_role IN ARRAY ARRAY[
                    'office_files_runtime', 'office_files_worker',
                    'messenger_runtime', 'messenger_worker',
                    'feed_runtime', 'feed_worker',
                    'ai_gateway_runtime', 'ai_gateway_worker'
                ] LOOP
                    IF EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = v_role) THEN
                        EXECUTE pg_catalog.format('GRANT USAGE ON SCHEMA access TO %I', v_role);
                        EXECUTE pg_catalog.format(
                            'GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) TO %I',
                            v_role
                        );
                        EXECUTE pg_catalog.format(
                            'GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) TO %I',
                            v_role
                        );
                    END IF;
                END LOOP;
            END $$;
            SQL);
    }
};
