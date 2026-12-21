<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'feed';
    }

    protected function ownerRole(): string
    {
        return 'feed_owner';
    }

    protected function targetSchema(): string
    {
        return 'feed';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{32}|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            -- F5.1: feed.publication_intents
            CREATE TABLE feed.publication_intents (
                account_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT uuidv7(),
                company_id uuid,
                origin_company_id uuid NOT NULL,
                scope_kind text NOT NULL CHECK (scope_kind IN ('company','holding')),
                surface_kind text NOT NULL CHECK (surface_kind IN ('company.feed','holding.feed','group.feed','dept.feed')),
                surface_target_id uuid NOT NULL,
                department_path ext.ltree,
                actor_id uuid NOT NULL,
                idempotency_key varchar(128) NOT NULL CHECK (length(btrim(idempotency_key)) > 0),
                post_id uuid NOT NULL,
                input_digest bytea NOT NULL CHECK (octet_length(input_digest) = 32),
                payload_ciphertext bytea CHECK (octet_length(payload_ciphertext) BETWEEN 1 AND 262144),
                payload_key_version varchar(96) COLLATE "C" CHECK (payload_key_version ~ '^[A-Za-z0-9._:-]{1,96}$'),
                operation_id uuid NOT NULL,
                state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','submitting','uncertain','published','failed','cancelled')),
                available_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                lease_token uuid,
                lease_expires_at timestamptz,
                lease_incarnation text,
                lease_generation text,
                fencing_token bigint NOT NULL DEFAULT 0 CHECK (fencing_token >= 0),
                package_post_id uuid,
                error_code varchar(96),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (account_id, id),
                UNIQUE (account_id, operation_id),
                UNIQUE (account_id, post_id),
                UNIQUE NULLS NOT DISTINCT (account_id, company_id, actor_id, idempotency_key),
                CHECK ((scope_kind = 'holding') = (company_id IS NULL)),
                CHECK (company_id IS NULL OR company_id = origin_company_id),
                CHECK ((surface_kind = 'holding.feed') = (company_id IS NULL)),
                CHECK (surface_kind <> 'holding.feed' OR surface_target_id = account_id),
                CHECK (surface_kind <> 'company.feed' OR surface_target_id = company_id),
                CHECK ((surface_kind = 'dept.feed') = (department_path IS NOT NULL)),
                CHECK ((payload_ciphertext IS NULL) = (payload_key_version IS NULL)),
                CHECK (state NOT IN ('pending','submitting','uncertain') OR payload_ciphertext IS NOT NULL),
                CHECK (num_nonnulls(lease_token, lease_expires_at, lease_incarnation, lease_generation) IN (0, 4)),
                CHECK (state <> 'submitting' OR lease_token IS NOT NULL),
                CHECK (lease_token IS NULL OR (state IN ('submitting','uncertain') AND fencing_token > 0)),
                CHECK ((state = 'published') = (package_post_id IS NOT NULL))
            );
            CREATE INDEX publication_intents_pending_idx ON feed.publication_intents (account_id, origin_company_id, company_id, available_at, id) WHERE state = 'pending';
            CREATE INDEX publication_intents_uncertain_idx ON feed.publication_intents (account_id, origin_company_id, company_id, available_at, id) WHERE state = 'uncertain';
            CREATE INDEX publication_intents_lease_idx ON feed.publication_intents (account_id, origin_company_id, company_id, lease_expires_at, id) WHERE lease_token IS NOT NULL;

            ALTER TABLE feed.publication_intents ENABLE ROW LEVEL SECURITY;
            ALTER TABLE feed.publication_intents FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON feed.publication_intents FROM PUBLIC;

            CREATE FUNCTION feed.publication_context_valid_v1() RETURNS boolean
            LANGUAGE sql STABLE SECURITY INVOKER SET search_path = pg_catalog, feed, pg_temp
            BEGIN ATOMIC
                SELECT COALESCE(current_setting('flexcrm.company_mode', true) IN ('scoped','holding_all')
                    AND NULLIF(current_setting('flexcrm.company_id', true), '')::uuid = ANY(
                        COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[])), false);
            END;
            REVOKE ALL ON FUNCTION feed.publication_context_valid_v1() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.publication_context_valid_v1() TO feed_runtime, feed_worker;

            CREATE FUNCTION feed.assert_publication_worker_scope_v1() RETURNS uuid
            LANGUAGE plpgsql STABLE SECURITY INVOKER SET search_path = pg_catalog, feed, pg_temp
            AS $scope$
            DECLARE
                aid uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                cid uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
                mode text := NULLIF(current_setting('flexcrm.company_mode', true), '');
                visible uuid[] := COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]);
            BEGIN
                IF SESSION_USER <> 'feed_worker' OR aid IS NULL OR cid IS NULL
                    OR (cid = ANY(visible)) IS DISTINCT FROM true
                    OR mode IS NULL OR mode NOT IN ('scoped','holding_all')
                    OR NOT EXISTS (
                        SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol = 'tenant.binding/1'
                            AND b.owner_id = 'tenant-postgres' AND b.resource_ref = 'account:' || aid::text
                            AND b.incarnation = current_setting('feed.publication_incarnation', true)
                            AND b.recovery_generation = current_setting('feed.publication_recovery_generation', true)
                    ) THEN
                    RAISE EXCEPTION 'tenant_scope_mismatch' USING ERRCODE = '42501';
                END IF;
                RETURN CASE WHEN mode = 'scoped' THEN cid END;
            END
            $scope$;
            REVOKE ALL ON FUNCTION feed.assert_publication_worker_scope_v1() FROM PUBLIC;

            CREATE POLICY publication_owner_read ON feed.publication_intents FOR SELECT TO feed_owner USING (
                account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
                AND origin_company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)
                AND (SELECT feed.publication_context_valid_v1())
                AND ((SESSION_USER = 'feed_worker'
                    AND (SELECT current_setting('flexcrm.company_mode', true)) IN ('scoped','holding_all')
                    AND company_id IS NOT DISTINCT FROM
                    (SELECT CASE WHEN current_setting('flexcrm.company_mode', true) = 'scoped'
                        THEN NULLIF(current_setting('flexcrm.company_id', true), '')::uuid END)) OR (
                    SESSION_USER = 'feed_runtime'
                    AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                    AND ((company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                          AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) IN ('scoped','holding_all'))
                        OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'))
                ))
            );
            CREATE POLICY publication_owner_write ON feed.publication_intents FOR UPDATE TO feed_owner USING (
                SESSION_USER = 'feed_worker' AND account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
                AND origin_company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)
                AND (SELECT feed.publication_context_valid_v1())
                AND company_id IS NOT DISTINCT FROM (SELECT CASE WHEN current_setting('flexcrm.company_mode', true) = 'scoped'
                    THEN NULLIF(current_setting('flexcrm.company_id', true), '')::uuid END)
            ) WITH CHECK (
                SESSION_USER = 'feed_worker' AND account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
                AND origin_company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)
                AND (SELECT feed.publication_context_valid_v1())
                AND company_id IS NOT DISTINCT FROM (SELECT CASE WHEN current_setting('flexcrm.company_mode', true) = 'scoped'
                    THEN NULLIF(current_setting('flexcrm.company_id', true), '')::uuid END)
            );
            CREATE POLICY publication_runtime_insert ON feed.publication_intents FOR INSERT TO feed_owner WITH CHECK (
                SESSION_USER = 'feed_runtime' AND
                account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
                AND origin_company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)
                AND (SELECT feed.publication_context_valid_v1())
                AND EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol = 'tenant.binding/1'
                    AND b.owner_id = 'tenant-postgres' AND b.resource_ref = 'account:' || publication_intents.account_id::text)
                AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                AND ((company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                     AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) IN ('scoped','holding_all')
                     AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]))
                    OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'))
                AND state = 'pending' AND lease_token IS NULL AND fencing_token = 0
            );

            CREATE FUNCTION feed.enqueue_publication_intent_v1(
                p_company uuid, p_key varchar, p_post uuid, p_digest bytea,
                p_payload_ciphertext bytea, p_payload_key_version varchar, p_operation uuid,
                p_surface text DEFAULT NULL, p_target uuid DEFAULT NULL, p_department_path ext.ltree DEFAULT NULL
            ) RETURNS TABLE (operation_id uuid, post_id uuid, state text)
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, feed, pg_temp
            AS $enqueue$
            DECLARE
                aid uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                actor uuid := NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;
                active_company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
                surface text := COALESCE(p_surface, CASE WHEN p_company IS NULL THEN 'holding.feed' ELSE 'company.feed' END);
                target uuid := COALESCE(p_target, CASE surface WHEN 'company.feed' THEN p_company WHEN 'holding.feed' THEN aid END);
                saved feed.publication_intents%ROWTYPE;
            BEGIN
                IF NOT feed.publication_context_valid_v1() THEN
                    RAISE EXCEPTION 'publication_context_denied' USING ERRCODE = '42501';
                END IF;
                IF NOT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(
                    'feed.publication_intent:' || aid::text || ':' || COALESCE(p_company::text, 'holding')
                        || ':' || actor::text || ':' || p_key, 6151
                )) THEN
                    RAISE EXCEPTION 'publication_in_progress' USING ERRCODE = '55P03';
                END IF;
                INSERT INTO feed.publication_intents AS i (account_id, company_id, origin_company_id, scope_kind, surface_kind, surface_target_id, department_path, actor_id,
                    idempotency_key, post_id, input_digest, payload_ciphertext, payload_key_version, operation_id)
                VALUES (aid, p_company, active_company, CASE WHEN p_company IS NULL THEN 'holding' ELSE 'company' END, surface, target, p_department_path, actor, p_key, p_post,
                    p_digest, p_payload_ciphertext, p_payload_key_version, p_operation)
                ON CONFLICT (account_id, company_id, actor_id, idempotency_key) DO NOTHING
                RETURNING i.* INTO saved;
                IF NOT FOUND THEN
                    SELECT i.* INTO saved FROM feed.publication_intents i
                    WHERE i.account_id = aid AND i.company_id IS NOT DISTINCT FROM p_company AND i.origin_company_id = active_company
                        AND i.actor_id = actor AND i.idempotency_key = p_key;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'publication_context_denied' USING ERRCODE = '42501';
                    END IF;
                    IF saved.input_digest IS DISTINCT FROM p_digest OR saved.surface_kind IS DISTINCT FROM surface
                        OR saved.surface_target_id IS DISTINCT FROM target
                        OR saved.department_path::text IS DISTINCT FROM p_department_path::text THEN
                        RAISE EXCEPTION 'publication_input_digest_mismatch' USING ERRCODE = '22023';
                    END IF;
                END IF;
                RETURN QUERY SELECT saved.operation_id, saved.post_id, saved.state;
            END
            $enqueue$;
            REVOKE ALL ON FUNCTION feed.enqueue_publication_intent_v1(uuid, varchar, uuid, bytea, bytea, varchar, uuid, text, uuid, ext.ltree) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.enqueue_publication_intent_v1(uuid, varchar, uuid, bytea, bytea, varchar, uuid, text, uuid, ext.ltree) TO feed_runtime;

            CREATE FUNCTION feed.read_publication_intent_v1(p_operation uuid)
            RETURNS TABLE (operation_id uuid, post_id uuid, state text, error_code varchar)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, feed, pg_temp
            BEGIN ATOMIC
                SELECT i.operation_id, i.post_id, i.state, i.error_code FROM feed.publication_intents i
                WHERE i.operation_id = p_operation AND i.actor_id = (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid)
                    AND i.origin_company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)
                    AND (SELECT feed.publication_context_valid_v1())
                    AND (i.company_id = ANY ((SELECT COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                        OR (i.company_id IS NULL AND (SELECT current_setting('flexcrm.company_mode', true)) = 'holding_all'))
                    AND EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol = 'tenant.binding/1'
                        AND b.owner_id = 'tenant-postgres' AND b.resource_ref = 'account:' || i.account_id::text);
            END;
            REVOKE ALL ON FUNCTION feed.read_publication_intent_v1(uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.read_publication_intent_v1(uuid) TO feed_runtime;

            CREATE FUNCTION feed.claim_publication_intent_v1(p_lease_seconds integer DEFAULT 30)
            RETURNS SETOF feed.publication_intents LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, feed, pg_temp
            AS $claim$
            DECLARE
                aid uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                company_scope uuid := feed.assert_publication_worker_scope_v1();
                active_company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
                incarnation text := current_setting('feed.publication_incarnation', true);
                generation text := current_setting('feed.publication_recovery_generation', true);
                claim_time timestamptz := clock_timestamp();
            BEGIN
                WITH expired AS (
                    SELECT i.id FROM feed.publication_intents i WHERE i.account_id = aid
                        AND i.origin_company_id = active_company AND i.company_id IS NOT DISTINCT FROM company_scope
                        AND i.state IN ('submitting','uncertain')
                        AND i.lease_token IS NOT NULL AND (i.lease_expires_at <= claim_time
                            OR i.lease_incarnation IS DISTINCT FROM incarnation OR i.lease_generation IS DISTINCT FROM generation)
                    ORDER BY i.lease_expires_at, i.id LIMIT 100 FOR UPDATE SKIP LOCKED
                )
                UPDATE feed.publication_intents i SET state = 'uncertain', lease_token = NULL, lease_expires_at = NULL,
                    lease_incarnation = NULL, lease_generation = NULL, updated_at = claim_time
                FROM expired e WHERE i.account_id = aid AND i.id = e.id;
                RETURN QUERY WITH available AS (
                    SELECT i.id FROM feed.publication_intents i WHERE i.account_id = aid AND i.origin_company_id = active_company
                        AND i.company_id IS NOT DISTINCT FROM company_scope AND i.state IN ('pending','uncertain')
                        AND i.available_at <= claim_time AND (i.lease_expires_at IS NULL OR i.lease_expires_at <= claim_time)
                    ORDER BY i.available_at, i.id LIMIT 1 FOR UPDATE SKIP LOCKED
                ) UPDATE feed.publication_intents i
                    SET state = CASE i.state WHEN 'pending' THEN 'submitting' ELSE 'uncertain' END,
                        lease_token = uuidv7(), lease_expires_at = claim_time + make_interval(secs => least(greatest(coalesce(p_lease_seconds, 30), 1), 120)),
                        lease_incarnation = incarnation, lease_generation = generation,
                        fencing_token = i.fencing_token + 1, updated_at = claim_time
                FROM available v WHERE i.account_id = aid AND i.id = v.id RETURNING i.*;
            END
            $claim$;
            REVOKE ALL ON FUNCTION feed.claim_publication_intent_v1(integer) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.claim_publication_intent_v1(integer) TO feed_worker;

            CREATE FUNCTION feed.complete_publication_intent_v1(
                p_id uuid, p_token uuid, p_fence bigint, p_state text, p_package_post_id uuid, p_error_code varchar
            ) RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, feed, pg_temp
            AS $complete$
            DECLARE
                aid uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                company_scope uuid := feed.assert_publication_worker_scope_v1();
                active_company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
            BEGIN
                IF p_state IS NULL OR p_state NOT IN ('published','uncertain','failed','cancelled') THEN
                    RAISE EXCEPTION 'invalid publication outcome' USING ERRCODE = '22023';
                END IF;
                WITH target AS (
                    SELECT i.id FROM feed.publication_intents i WHERE i.account_id = aid AND i.id = p_id AND i.origin_company_id = active_company
                        AND i.company_id IS NOT DISTINCT FROM company_scope
                        AND i.lease_incarnation = current_setting('feed.publication_incarnation', true)
                        AND i.lease_generation = current_setting('feed.publication_recovery_generation', true)
                        AND i.state IN ('submitting','uncertain') AND i.lease_token = p_token AND i.fencing_token = p_fence
                        AND i.lease_expires_at > clock_timestamp()
                        AND (p_state <> 'published' OR EXISTS (
                            SELECT FROM feed.post_meta p JOIN feed.stream_entries s ON s.post_id = p.post_id
                                AND s.company_id IS NOT DISTINCT FROM p.company_id
                            JOIN feed.backend_bindings b ON b.canonical_id = p.post_id AND b.company_id IS NOT DISTINCT FROM p.company_id
                                AND b.entity_kind = 'post' AND b.driver = 'sockit' AND b.external_id = p_package_post_id::text
                            WHERE p.post_id = i.post_id AND p.company_id IS NOT DISTINCT FROM i.company_id AND p.author_id = i.actor_id
                                AND p.surface_kind = i.surface_kind AND p.surface_target_id = i.surface_target_id
                                AND p.dept_path::text IS NOT DISTINCT FROM i.department_path::text
                        )) FOR NO KEY UPDATE NOWAIT
                ) UPDATE feed.publication_intents i SET state = p_state, package_post_id = p_package_post_id, error_code = p_error_code,
                    lease_token = NULL, lease_expires_at = NULL, lease_incarnation = NULL, lease_generation = NULL, updated_at = clock_timestamp(),
                    available_at = CASE WHEN p_state = 'uncertain' THEN clock_timestamp() + interval '30 seconds' ELSE i.available_at END
                FROM target t WHERE i.account_id = aid AND i.id = t.id;
                RETURN FOUND;
            END
            $complete$;
            REVOKE ALL ON FUNCTION feed.complete_publication_intent_v1(uuid, uuid, bigint, text, uuid, varchar) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.complete_publication_intent_v1(uuid, uuid, bigint, text, uuid, varchar) TO feed_worker;

            -- F5.1: feed.post_subjects
            CREATE TABLE feed.post_subjects (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id uuid,
                post_id uuid NOT NULL REFERENCES feed.post_meta(post_id),
                subject_company_id uuid NOT NULL,
                subject_type text NOT NULL CHECK (subject_type IN ('event', 'task', 'deal', 'file', 'document', 'canvas')),
                subject_id uuid NOT NULL,
                ordinal integer NOT NULL CHECK (ordinal > 0),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (post_id, ordinal),
                UNIQUE (post_id, subject_company_id, subject_type, subject_id),
                CHECK (company_id IS NULL OR company_id = subject_company_id)
            );
            CREATE INDEX post_subjects_subject_idx ON feed.post_subjects (subject_company_id, subject_type, subject_id, post_id);

            ALTER TABLE feed.post_subjects ENABLE ROW LEVEL SECURITY;
            ALTER TABLE feed.post_subjects FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON feed.post_subjects FROM PUBLIC, feed_runtime, feed_worker;
            GRANT SELECT, INSERT ON feed.post_subjects TO feed_runtime;

            CREATE POLICY post_subjects_read ON feed.post_subjects FOR SELECT TO feed_runtime USING (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND EXISTS (SELECT FROM feed.post_meta p
                    WHERE p.post_id = post_subjects.post_id AND p.company_id IS NOT DISTINCT FROM post_subjects.company_id)
                AND (company_id IS NOT NULL OR (SELECT feed.publication_context_valid_v1()))
                AND subject_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            );
            CREATE POLICY post_subjects_insert ON feed.post_subjects FOR INSERT TO feed_runtime WITH CHECK (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND EXISTS (SELECT FROM feed.post_meta p
                    WHERE p.post_id = post_subjects.post_id AND p.company_id IS NOT DISTINCT FROM post_subjects.company_id)
                AND (company_id IS NOT NULL OR (SELECT feed.publication_context_valid_v1()))
                AND subject_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                AND ((company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
                    OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'
                        AND (SELECT feed.publication_context_valid_v1())))
            );

            -- F5.1: project-feed-host-write
            GRANT INSERT (post_id, company_id, surface_kind, surface_target_id, group_id, dept_path, kind, requires_ack,
                applicable_to_new_hires, ack_deadline_at, pinned_until, author_id) ON feed.post_meta TO feed_worker;
            GRANT INSERT (post_id, company_id, surface_kind, group_id, dept_path, kind, requires_ack, pinned_until,
                author_id, title, body_plain, body_document, published_at) ON feed.stream_entries TO feed_worker;
            GRANT INSERT (entity_kind, canonical_id, driver, company_id, external_id) ON feed.backend_bindings TO feed_worker;
            GRANT INSERT (company_id, post_id, subject_company_id, subject_type, subject_id, ordinal) ON feed.post_subjects TO feed_worker;

            CREATE POLICY project_worker_insert ON feed.post_meta FOR INSERT TO feed_worker WITH CHECK (
                surface_kind = 'group.feed' AND dept_path IS NULL
                AND author_id = (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid)
                AND EXISTS (SELECT FROM feed.project_group_scopes s WHERE s.company_id = post_meta.company_id AND s.group_id = post_meta.group_id
                    AND s.project_id = (SELECT NULLIF(current_setting('feed.project_write_project_id', true), '')::uuid)
                    AND s.acl_epoch = (SELECT NULLIF(current_setting('feed.project_write_epoch', true), '')::bigint) AND s.write_state = 'active')
            );

            CREATE FUNCTION feed.matches_project_post_scope_v1(p_company uuid, p_post uuid) RETURNS boolean
            LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, feed, pg_temp
            AS $parent$
            DECLARE linked_group uuid;
            BEGIN
                SELECT p.group_id INTO linked_group FROM feed.post_meta p
                WHERE p.company_id = p_company AND p.post_id = p_post AND p.surface_kind = 'group.feed'
                    AND p.author_id = (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid);
                IF NOT FOUND THEN
                    RETURN false;
                END IF;
                PERFORM feed.lock_project_group_write_v1(p_company,
                    NULLIF(current_setting('feed.project_write_project_id', true), '')::uuid, linked_group,
                    NULLIF(current_setting('feed.project_write_epoch', true), '')::bigint);
                RETURN true;
            END
            $parent$;
            REVOKE ALL ON FUNCTION feed.matches_project_post_scope_v1(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.matches_project_post_scope_v1(uuid, uuid) TO feed_worker;

            CREATE POLICY project_worker_insert ON feed.stream_entries FOR INSERT TO feed_worker WITH CHECK (
                surface_kind = 'group.feed' AND feed.matches_project_post_scope_v1(company_id, post_id)
                AND EXISTS (SELECT FROM feed.post_meta p WHERE p.company_id = stream_entries.company_id AND p.post_id = stream_entries.post_id
                    AND p.group_id = stream_entries.group_id AND p.author_id = stream_entries.author_id)
            );
            CREATE POLICY project_worker_insert ON feed.backend_bindings FOR INSERT TO feed_worker WITH CHECK (
                entity_kind = 'post' AND driver = 'sockit' AND feed.matches_project_post_scope_v1(company_id, canonical_id)
            );
            CREATE POLICY project_worker_insert ON feed.post_subjects FOR INSERT TO feed_worker WITH CHECK (
                company_id = subject_company_id AND feed.matches_project_post_scope_v1(company_id, post_id)
            );

            -- F5.1: standard-feed-host-write
            CREATE FUNCTION feed.active_publication_tx_v1()
            RETURNS TABLE (account_id uuid, company_id uuid, actor_id uuid, post_id uuid, surface text, target uuid, department_path ext.ltree)
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, feed, pg_temp
            AS $active$
            DECLARE
                aid uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                cid uuid;
                target_id uuid := NULLIF(current_setting('feed.publication_target_id', true), '')::uuid;
                requested_surface text := NULLIF(current_setting('feed.publication_surface', true), '');
            BEGIN
                IF NULLIF(current_setting('feed.publication_intent_id', true), '') IS NULL THEN
                    RETURN;
                END IF;
                cid := feed.assert_publication_worker_scope_v1();
                IF NULLIF(current_setting('flexcrm.active_role_id', true), '')::uuid IS NULL THEN
                    RETURN;
                END IF;
                IF (requested_surface = 'company.feed' AND cid IS NOT NULL AND target_id = cid)
                    OR (requested_surface = 'holding.feed' AND cid IS NULL AND target_id = aid)
                    OR (requested_surface IN ('group.feed','dept.feed') AND cid IS NOT NULL AND target_id IS NOT NULL) THEN
                    RETURN QUERY SELECT i.account_id, i.company_id, i.actor_id, i.post_id, requested_surface, target_id, i.department_path
                    FROM feed.publication_intents i
                    WHERE i.account_id = aid AND i.company_id IS NOT DISTINCT FROM cid
                        AND i.origin_company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)
                        AND i.id = NULLIF(current_setting('feed.publication_intent_id', true), '')::uuid
                        AND i.actor_id = NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid
                        AND i.surface_kind = requested_surface AND i.surface_target_id = target_id
                        AND (i.surface_kind <> 'dept.feed' OR feed.feed_department_matches_v1(i.company_id, i.surface_target_id, i.department_path))
                        AND i.input_digest = decode(NULLIF(current_setting('feed.publication_input_digest', true), ''), 'hex')
                        AND i.state IN ('submitting','uncertain')
                        AND i.lease_token = NULLIF(current_setting('feed.publication_lease_token', true), '')::uuid
                        AND i.fencing_token = NULLIF(current_setting('feed.publication_fence', true), '')::bigint
                        AND i.lease_incarnation = current_setting('feed.publication_incarnation', true)
                        AND i.lease_generation = current_setting('feed.publication_recovery_generation', true)
                        AND i.lease_expires_at > clock_timestamp() FOR NO KEY UPDATE NOWAIT;
                END IF;
            END
            $active$;
            REVOKE ALL ON FUNCTION feed.active_publication_tx_v1() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.active_publication_tx_v1() TO feed_worker;

            CREATE FUNCTION feed.matches_publication_receipt_v1(p_namespace text, p_key text, p_digest text, p_actor_ref text,
                p_actor_kind text, p_on_behalf_of text, p_guard text)
            RETURNS boolean LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, feed, pg_temp
            AS $receipt$
            BEGIN
                IF p_actor_ref IS DISTINCT FROM 'service:feed-publisher' OR p_actor_kind IS DISTINCT FROM 'service' THEN
                    RETURN false;
                END IF;
                RETURN EXISTS (SELECT FROM feed.active_publication_tx_v1() i
                    WHERE p_namespace = i.account_id::text || '/flexcrm.social/feed.posts/posts.create'
                    AND p_key = i.post_id::text
                    AND p_digest = current_setting('feed.publication_sockit_digest', true)
                    AND p_on_behalf_of = 'user:' || i.actor_id::text
                    AND p_guard::jsonb #>> '{surface,host}' = CASE i.surface
                        WHEN 'company.feed' THEN 'company:' || i.target::text
                        WHEN 'holding.feed' THEN 'holding:' || i.target::text
                        WHEN 'group.feed' THEN 'group:' || i.company_id::text || ':' || i.target::text
                        WHEN 'dept.feed' THEN 'department:' || i.target::text
                    END
                    AND (i.surface <> 'dept.feed' OR feed.can_read_feed_audience_v1(i.company_id, i.surface, i.department_path, NULL))
                    AND (i.surface <> 'group.feed' OR feed.can_read_feed_audience_v1(i.company_id, i.surface, NULL, i.target)));
            END
            $receipt$;
            REVOKE ALL ON FUNCTION feed.matches_publication_receipt_v1(text, text, text, text, text, text, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.matches_publication_receipt_v1(text, text, text, text, text, text, text) TO feed_worker;

            CREATE POLICY delegated_feed_receipt_read ON feed.sck_receipts FOR SELECT TO feed_worker
                USING (feed.matches_publication_receipt_v1(namespace, command_key, digest, actor_ref, actor_kind, on_behalf_of, guard_context));
            CREATE POLICY delegated_feed_receipt_insert ON feed.sck_receipts FOR INSERT TO feed_worker WITH CHECK (
                outcome IS NULL AND feed.matches_publication_receipt_v1(namespace, command_key, digest, actor_ref, actor_kind, on_behalf_of, guard_context));
            CREATE POLICY delegated_feed_receipt_settle ON feed.sck_receipts FOR UPDATE TO feed_worker
                USING (feed.matches_publication_receipt_v1(namespace, command_key, digest, actor_ref, actor_kind, on_behalf_of, guard_context))
                WITH CHECK (outcome IN ('confirmed','rejected')
                    AND feed.matches_publication_receipt_v1(namespace, command_key, digest, actor_ref, actor_kind, on_behalf_of, guard_context));

            CREATE FUNCTION feed.keep_delegated_publication_receipt_v1() RETURNS trigger
            LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, feed, pg_temp
            AS $terminal$
            BEGIN
                IF OLD.outcome IS NOT NULL THEN
                    RAISE EXCEPTION 'publication_receipt_terminal' USING ERRCODE = '42501';
                END IF;
                IF ROW(OLD.id, OLD.namespace, OLD.command_key, OLD.digest, OLD.actor_ref, OLD.actor_kind, OLD.on_behalf_of, OLD.guard_context)
                    IS DISTINCT FROM ROW(NEW.id, NEW.namespace, NEW.command_key, NEW.digest, NEW.actor_ref, NEW.actor_kind, NEW.on_behalf_of, NEW.guard_context) THEN
                    RAISE EXCEPTION 'publication_receipt_identity_immutable' USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END
            $terminal$;
            REVOKE ALL ON FUNCTION feed.keep_delegated_publication_receipt_v1() FROM PUBLIC;
            CREATE TRIGGER keep_delegated_publication_receipt BEFORE UPDATE ON feed.sck_receipts
                FOR EACH ROW WHEN (OLD.actor_kind = 'service' AND OLD.actor_ref IN ('service:feed-publisher','service:feed-surface-provisioner'))
                EXECUTE FUNCTION feed.keep_delegated_publication_receipt_v1();

            CREATE FUNCTION feed.matches_publication_department_v1(p_installation text, p_panel text, p_type text, p_host text, p_kind text)
            RETURNS boolean LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, feed, pg_temp
            AS $department$
            BEGIN
                IF p_type IS DISTINCT FROM 'department' OR p_panel IS DISTINCT FROM 'flexcrm.social'
                    OR p_kind IS DISTINCT FROM 'flexcrm.department-feed' THEN
                    RETURN false;
                END IF;
                RETURN EXISTS (SELECT FROM feed.active_publication_tx_v1() i WHERE i.surface = 'dept.feed'
                    AND i.account_id::text = p_installation AND i.target::text = p_host
                    AND feed.can_read_feed_audience_v1(i.company_id, i.surface, i.department_path, NULL));
            END
            $department$;
            REVOKE ALL ON FUNCTION feed.matches_publication_department_v1(text, text, text, text, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.matches_publication_department_v1(text, text, text, text, text) TO feed_worker;

            CREATE POLICY department_publication_select ON feed.sck_posts FOR SELECT TO feed_worker
                USING (feed.matches_publication_department_v1(installation, panel, host_type, host_key, surface_kind));
            CREATE POLICY department_publication_insert ON feed.sck_posts FOR INSERT TO feed_worker
                WITH CHECK (author_ref = 'service:feed-publisher' AND revision = 1
                    AND feed.matches_publication_department_v1(installation, panel, host_type, host_key, surface_kind));
            CREATE POLICY department_publication_select ON feed.sck_surface_instances FOR SELECT TO feed_worker
                USING (feed.matches_publication_department_v1(installation, panel, host_type, host_key, kind));
            CREATE POLICY department_publication_lock ON feed.sck_surface_instances FOR UPDATE TO feed_worker
                USING (feed.matches_publication_department_v1(installation, panel, host_type, host_key, kind)) WITH CHECK (false);
            CREATE POLICY department_publication_insert ON feed.sck_outbox FOR INSERT TO feed_worker
                WITH CHECK (feed.matches_publication_department_v1(installation, panel, host_type, host_key, kind));
            CREATE POLICY department_publication_revision_read ON feed.sck_post_revisions FOR SELECT TO feed_worker
                USING (EXISTS (SELECT FROM feed.active_publication_tx_v1() i
                    JOIN feed.sck_receipts r ON r.namespace = i.account_id::text || '/flexcrm.social/feed.posts/posts.create'
                        AND r.command_key = i.post_id::text
                    JOIN feed.sck_posts p ON p.id = sck_post_revisions.post_id AND r.resource->>'id' = p.id::text
                    WHERE i.surface = 'dept.feed' AND p.author_ref = 'service:feed-publisher'
                      AND r.outcome = 'confirmed' AND r.revision = sck_post_revisions.revision
                      AND r.resource->>'kind' = 'post' AND r.resource->>'panel' = 'flexcrm.social'
                      AND feed.matches_publication_department_v1(p.installation, p.panel, p.host_type, p.host_key, p.surface_kind)
                      AND feed.matches_publication_receipt_v1(r.namespace, r.command_key, r.digest, r.actor_ref,
                          r.actor_kind, r.on_behalf_of, r.guard_context)));
            CREATE POLICY department_publication_insert ON feed.sck_post_revisions FOR INSERT TO feed_worker
                WITH CHECK (actor_ref = 'service:feed-publisher' AND action = 'create' AND revision = 1 AND EXISTS (
                    SELECT FROM feed.sck_posts p WHERE p.id = sck_post_revisions.post_id AND p.author_ref = 'service:feed-publisher'
                        AND feed.matches_publication_department_v1(p.installation, p.panel, p.host_type, p.host_key, p.surface_kind)));

            CREATE FUNCTION feed.matches_standard_post_v1(p_post uuid, p_company uuid, p_surface text, p_target uuid, p_author uuid, p_department ext.ltree)
            RETURNS boolean LANGUAGE sql SECURITY INVOKER SET search_path = pg_catalog, feed, pg_temp
            BEGIN ATOMIC
                SELECT CASE WHEN p_surface IN ('company.feed','holding.feed','dept.feed','group.feed') THEN EXISTS (SELECT FROM feed.active_publication_tx_v1() i
                    JOIN feed.sck_receipts r ON r.namespace = i.account_id::text || '/flexcrm.social/feed.posts/posts.create'
                        AND r.command_key = i.post_id::text
                    JOIN feed.sck_posts p ON p.id = NULLIF(current_setting('feed.publication_package_post_id', true), '')::uuid
                        AND p.installation = i.account_id::text AND p.host_key = CASE WHEN i.surface = 'group.feed'
                            THEN i.company_id::text || ':' || i.target::text ELSE i.target::text END
                        AND p.panel = 'flexcrm.social' AND p.publication_state = 'published'
                        AND p.host_type = CASE i.surface WHEN 'company.feed' THEN 'company' WHEN 'holding.feed' THEN 'holding'
                            WHEN 'dept.feed' THEN 'department' WHEN 'group.feed' THEN 'group' END
                        AND ((i.surface = 'company.feed' AND p.surface_kind IN ('flexcrm.company-feed','flexcrm.announcements'))
                            OR (i.surface = 'holding.feed' AND p.surface_kind = 'flexcrm.holding-feed')
                            OR (i.surface = 'dept.feed' AND p.surface_kind = 'flexcrm.department-feed')
                            OR (i.surface = 'group.feed' AND p.surface_kind = 'flexcrm.group-feed'))
                    WHERE i.post_id = p_post AND i.company_id IS NOT DISTINCT FROM p_company
                        AND i.surface = p_surface AND i.target = p_target AND i.actor_id = p_author
                        AND i.department_path::text IS NOT DISTINCT FROM p_department::text
                        AND (i.surface <> 'group.feed' OR (EXISTS (SELECT FROM feed.sck_groups g WHERE g.id = i.target
                            AND g.installation = i.account_id::text AND g.host_type = 'group'
                            AND g.host_key = i.company_id::text || ':' || i.target::text)
                            AND NOT EXISTS (SELECT FROM feed.project_group_scopes g WHERE g.company_id = i.company_id AND g.group_id = i.target)))
                        AND feed.can_read_feed_audience_v1(i.company_id, i.surface, i.department_path,
                            CASE WHEN i.surface = 'group.feed' THEN i.target END)
                        AND r.outcome = 'confirmed' AND r.resource->>'id' = p.id::text AND r.resource->>'kind' = 'post'
                        AND r.resource->>'panel' = 'flexcrm.social'
                        AND feed.matches_publication_receipt_v1(r.namespace, r.command_key, r.digest, r.actor_ref,
                            r.actor_kind, r.on_behalf_of, r.guard_context)) ELSE false END;
            END;
            REVOKE ALL ON FUNCTION feed.matches_standard_post_v1(uuid, uuid, text, uuid, uuid, ext.ltree) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.matches_standard_post_v1(uuid, uuid, text, uuid, uuid, ext.ltree) TO feed_worker;

            CREATE POLICY standard_worker_insert ON feed.post_meta FOR INSERT TO feed_worker WITH CHECK (
                (surface_kind <> 'holding.feed' OR NOT requires_ack)
                AND feed.matches_standard_post_v1(post_id, company_id, surface_kind, surface_target_id, author_id, dept_path)
            );

            CREATE FUNCTION feed.matches_standard_host_child_v1(p_company uuid, p_post uuid) RETURNS boolean
            LANGUAGE sql SECURITY INVOKER SET search_path = pg_catalog, feed, pg_temp
            BEGIN ATOMIC
                SELECT EXISTS (SELECT FROM feed.post_meta p WHERE p.company_id IS NOT DISTINCT FROM p_company
                    AND p.post_id = p_post AND feed.matches_standard_post_v1(p.post_id, p.company_id, p.surface_kind, p.surface_target_id, p.author_id, p.dept_path));
            END;
            REVOKE ALL ON FUNCTION feed.matches_standard_host_child_v1(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.matches_standard_host_child_v1(uuid, uuid) TO feed_worker;

            CREATE POLICY standard_worker_insert ON feed.stream_entries FOR INSERT TO feed_worker WITH CHECK (
                feed.matches_standard_host_child_v1(company_id, post_id)
                AND EXISTS (SELECT FROM feed.post_meta p WHERE p.company_id IS NOT DISTINCT FROM stream_entries.company_id
                    AND p.post_id = stream_entries.post_id AND p.surface_kind = stream_entries.surface_kind AND p.author_id = stream_entries.author_id
                    AND p.group_id IS NOT DISTINCT FROM stream_entries.group_id
                    AND p.dept_path::text IS NOT DISTINCT FROM stream_entries.dept_path::text
                    AND p.kind = stream_entries.kind AND p.requires_ack = stream_entries.requires_ack)
            );
            CREATE POLICY standard_worker_insert ON feed.backend_bindings FOR INSERT TO feed_worker WITH CHECK (
                entity_kind = 'post' AND driver = 'sockit' AND external_id = current_setting('feed.publication_package_post_id', true)
                AND feed.matches_standard_host_child_v1(company_id, canonical_id)
            );
            CREATE POLICY standard_worker_insert ON feed.post_subjects FOR INSERT TO feed_worker WITH CHECK (
                (company_id = subject_company_id OR (company_id IS NULL AND subject_company_id = ANY(
                    (SELECT COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])))
                AND feed.matches_standard_host_child_v1(company_id, post_id)
            );

            DO $policies$
            DECLARE target text;
            BEGIN
                FOREACH target IN ARRAY ARRAY['post_meta','stream_entries','backend_bindings'] LOOP
                    EXECUTE format('CREATE POLICY publication_projection_visible ON feed.%I FOR SELECT TO feed_owner USING (
                        SESSION_USER = ''feed_worker'' AND (SELECT feed.publication_context_valid_v1()) AND ((company_id = (SELECT NULLIF(current_setting(''flexcrm.company_id'', true), '''')::uuid)
                            AND (SELECT current_setting(''flexcrm.company_mode'', true)) = ''scoped''
                            AND company_id = ANY((SELECT COALESCE(NULLIF(current_setting(''flexcrm.visible_company_ids'', true), ''''), ''{}'')::uuid[])::uuid[]))
                            OR (company_id IS NULL AND (SELECT current_setting(''flexcrm.company_mode'', true)) = ''holding_all'')))', target);
                END LOOP;
            END
            $policies$;

            -- F5.1: feed-department-provisioning
            CREATE FUNCTION feed.matches_department_provision_scope_v1(
                p_installation text, p_panel text, p_type text, p_host text, p_kind text
            ) RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, feed, pg_temp
            AS $department$
            DECLARE
                cid uuid;
                department_id uuid := NULLIF(current_setting('feed.department_provision_id', true), '')::uuid;
                department_path ext.ltree := NULLIF(current_setting('feed.department_provision_path', true), '')::ext.ltree;
            BEGIN
                IF SESSION_USER <> 'feed_worker' OR department_id IS NULL
                    OR NULLIF(current_setting('feed.department_provision_key', true), '') IS NULL
                    OR NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid IS NULL
                    OR NULLIF(current_setting('flexcrm.active_role_id', true), '')::uuid IS NULL
                    OR p_installation IS DISTINCT FROM current_setting('flexcrm.account_id', true)
                    OR p_panel IS DISTINCT FROM 'flexcrm.social' OR p_type IS DISTINCT FROM 'department'
                    OR p_kind IS DISTINCT FROM 'flexcrm.department-feed' OR p_host IS DISTINCT FROM department_id::text THEN
                    RETURN false;
                END IF;
                cid := feed.assert_publication_worker_scope_v1();
                RETURN cid IS NOT NULL AND COALESCE(feed.feed_department_matches_v1(cid, department_id, department_path), false);
            END
            $department$;
            REVOKE ALL ON FUNCTION feed.matches_department_provision_scope_v1(text, text, text, text, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.matches_department_provision_scope_v1(text, text, text, text, text) TO feed_worker;

            CREATE POLICY department_provision_read ON feed.sck_surface_instances FOR SELECT TO feed_worker
                USING (feed.matches_department_provision_scope_v1(installation, panel, host_type, host_key, kind));
            CREATE POLICY department_provision_lock ON feed.sck_surface_instances FOR UPDATE TO feed_worker
                USING (feed.matches_department_provision_scope_v1(installation, panel, host_type, host_key, kind)) WITH CHECK (false);
            CREATE POLICY department_provision_create ON feed.sck_surface_instances FOR INSERT TO feed_worker WITH CHECK (
                incarnation = 1 AND revision = 1 AND privacy_generation = 1 AND source_generation = 1
                AND lifecycle = 'live' AND deleted_at IS NULL
                AND feed.matches_department_provision_scope_v1(installation, panel, host_type, host_key, kind)
            );
            CREATE POLICY department_provision_tombstone_read ON feed.sck_tombstones FOR SELECT TO feed_worker
                USING (feed.matches_department_provision_scope_v1(installation, panel, host_type, host_key, kind));
            CREATE POLICY department_provision_outbox ON feed.sck_outbox FOR INSERT TO feed_worker
                WITH CHECK (incarnation = 1 AND feed.matches_department_provision_scope_v1(installation, panel, host_type, host_key, kind));

            CREATE FUNCTION feed.matches_department_provision_receipt_v1(
                p_namespace text, p_key text, p_digest text, p_actor_ref text, p_actor_kind text, p_on_behalf_of text, p_guard text
            ) RETURNS boolean LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, feed, pg_temp
            AS $receipt$
            DECLARE
                aid text := NULLIF(current_setting('flexcrm.account_id', true), '');
                target text := NULLIF(current_setting('feed.department_provision_id', true), '');
            BEGIN
                IF p_actor_ref IS DISTINCT FROM 'service:feed-surface-provisioner' OR p_actor_kind IS DISTINCT FROM 'service'
                    OR target IS NULL OR p_namespace IS DISTINCT FROM aid || '/flexcrm.social/feed.surfaces/sockit.surfaces.create'
                    OR p_key IS DISTINCT FROM current_setting('feed.department_provision_key', true)
                    OR p_digest IS DISTINCT FROM current_setting('feed.department_provision_digest', true)
                    OR p_on_behalf_of IS DISTINCT FROM 'user:' || NULLIF(current_setting('flexcrm.actor_id', true), '')
                    OR (p_guard::jsonb #>> '{surface,host}') IS DISTINCT FROM 'department:' || target THEN
                    RETURN false;
                END IF;
                RETURN feed.matches_department_provision_scope_v1(aid, 'flexcrm.social', 'department', target, 'flexcrm.department-feed');
            END
            $receipt$;
            REVOKE ALL ON FUNCTION feed.matches_department_provision_receipt_v1(text, text, text, text, text, text, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION feed.matches_department_provision_receipt_v1(text, text, text, text, text, text, text) TO feed_worker;

            CREATE POLICY department_provision_receipt_read ON feed.sck_receipts FOR SELECT TO feed_worker
                USING (feed.matches_department_provision_receipt_v1(namespace, command_key, digest, actor_ref, actor_kind, on_behalf_of, guard_context));
            CREATE POLICY department_provision_receipt_insert ON feed.sck_receipts FOR INSERT TO feed_worker WITH CHECK (
                outcome IS NULL AND feed.matches_department_provision_receipt_v1(namespace, command_key, digest, actor_ref, actor_kind, on_behalf_of, guard_context));
            CREATE POLICY department_provision_receipt_settle ON feed.sck_receipts FOR UPDATE TO feed_worker
                USING (feed.matches_department_provision_receipt_v1(namespace, command_key, digest, actor_ref, actor_kind, on_behalf_of, guard_context))
                WITH CHECK (outcome IN ('confirmed','rejected')
                    AND feed.matches_department_provision_receipt_v1(namespace, command_key, digest, actor_ref, actor_kind, on_behalf_of, guard_context));
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Feed publication intents and post subjects must survive application rollback.');
    }
};
