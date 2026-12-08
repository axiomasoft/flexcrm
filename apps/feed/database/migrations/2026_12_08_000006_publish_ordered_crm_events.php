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
        return 'integration';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE integration.ordered_event_streams (
                stream_key text PRIMARY KEY, last_sequence bigint NOT NULL CHECK (last_sequence >= 1)
            );
            REVOKE ALL ON integration.ordered_event_streams FROM PUBLIC, crm_core_runtime, crm_core_worker;

            CREATE FUNCTION integration.publish_ordered_event_v1(
                p_event_id uuid, p_producer_cell text, p_routing_scope text, p_event_type text, p_aggregate text,
                p_caller_sequence bigint, p_account_id uuid, p_scope_id uuid, p_origin_scope_type text, p_origin_scope_id text,
                p_actor_type text, p_actor_id uuid, p_active_role_id uuid, p_revision bigint, p_payload jsonb, p_digest varchar,
                p_traceparent varchar, p_causation_id uuid, p_correlation_id uuid, p_occurred_at timestamptz,
                p_headers jsonb, p_consumers text[], p_schema_version integer
            ) RETURNS timestamptz LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, integration, pg_temp AS $$
            DECLARE
                ordered_key text;
                position bigint;
            BEGIN
                IF session_user NOT IN ('crm_core_runtime', 'crm_core_worker') OR p_producer_cell IS DISTINCT FROM 'crm'
                    OR p_routing_scope IS DISTINCT FROM 'intra_account' OR p_origin_scope_type IS DISTINCT FROM 'company'
                    OR p_account_id IS NULL OR p_account_id IS DISTINCT FROM NULLIF(current_setting('flexcrm.account_id', true), '')::uuid
                    OR p_scope_id IS NULL OR p_scope_id IS DISTINCT FROM NULLIF(current_setting('flexcrm.company_id', true), '')::uuid
                    OR p_origin_scope_id IS DISTINCT FROM p_scope_id::text
                    OR p_actor_id IS DISTINCT FROM NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid
                    OR p_active_role_id IS DISTINCT FROM NULLIF(current_setting('flexcrm.active_role_id', true), '')::uuid THEN
                    RAISE EXCEPTION 'CRM publication scope does not match the transaction' USING ERRCODE = '42501';
                END IF;
                IF p_caller_sequence IS NOT NULL OR p_aggregate IS NULL OR length(p_aggregate) NOT BETWEEN 1 AND 191
                    OR NOT EXISTS (SELECT FROM unnest(p_consumers) AS consumer(name) WHERE btrim(consumer.name) <> '') THEN
                    RAISE EXCEPTION 'An ordered publication requires an aggregate, a consumer and a database-assigned sequence' USING ERRCODE = '22023';
                END IF;
                -- Each declared consumer subscribes to one event kind. The new key cannot collide with historical aggregate cursors.
                ordered_key := 'ordered-v2:' || encode(sha256(convert_to(jsonb_build_array(
                    p_producer_cell, p_account_id, p_scope_id, p_aggregate, p_event_type)::text, 'UTF8')), 'hex');
                IF NOT pg_try_advisory_xact_lock(hashtextextended(ordered_key, 0)) THEN
                    RAISE EXCEPTION 'Ordered event stream is busy' USING ERRCODE = '55P03';
                END IF;
                INSERT INTO integration.ordered_event_streams AS stream (stream_key, last_sequence) VALUES (ordered_key, 1)
                ON CONFLICT (stream_key) DO UPDATE SET last_sequence = stream.last_sequence + 1 RETURNING last_sequence INTO position;
                -- A newly subscribed consumer starts at its first delivery. Earlier subscriptions retain their existing fences.
                INSERT INTO integration.consumer_stream_cursors (consumer_name, stream_key, last_acked_seq)
                    SELECT DISTINCT btrim(consumer.name), ordered_key, position - 1 FROM unnest(p_consumers) AS consumer(name)
                    WHERE btrim(consumer.name) <> '' ON CONFLICT (consumer_name, stream_key) DO NOTHING;
                -- The counter, immutable envelope and all deliveries commit or roll back as one SQL statement.
                RETURN integration.publish_event_v1(p_event_id, p_producer_cell, p_routing_scope, p_event_type, ordered_key, position,
                    p_account_id, p_scope_id, p_origin_scope_type, p_origin_scope_id, p_actor_type, p_actor_id, p_active_role_id,
                    p_revision, p_payload, p_digest, p_traceparent, p_causation_id, p_correlation_id, p_occurred_at,
                    p_headers, p_consumers, p_schema_version);
            END;
            $$;
            REVOKE ALL ON FUNCTION integration.publish_ordered_event_v1(uuid,text,text,text,text,bigint,uuid,uuid,text,text,text,uuid,uuid,bigint,jsonb,varchar,varchar,uuid,uuid,timestamptz,jsonb,text[],integer) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION integration.publish_ordered_event_v1(uuid,text,text,text,text,bigint,uuid,uuid,text,text,text,uuid,uuid,bigint,jsonb,varchar,varchar,uuid,uuid,timestamptz,jsonb,text[],integer) TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION integration.publish_ordered_event_v1(uuid,text,text,text,text,bigint,uuid,uuid,text,text,text,uuid,uuid,bigint,jsonb,varchar,varchar,uuid,uuid,timestamptz,jsonb,text[],integer);
            DROP TABLE integration.ordered_event_streams;
            SQL);
    }
};
