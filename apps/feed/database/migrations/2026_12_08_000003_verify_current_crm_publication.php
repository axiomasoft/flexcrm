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
            CREATE FUNCTION integration.has_current_crm_publication_v1(
                p_account uuid, p_company uuid, p_actor uuid, p_role uuid,
                p_kind text, p_stream text, p_revision bigint, p_payload jsonb, p_consumers text[]
            ) RETURNS boolean LANGUAGE sql STABLE STRICT SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            BEGIN ATOMIC
                SELECT cardinality(p_consumers) > 0 AND EXISTS (
                    SELECT FROM integration.events AS event
                    WHERE event.created_at >= transaction_timestamp() AND event.tx_id = pg_current_xact_id()
                      AND event.account_id = p_account AND event.scope_id = p_company
                      AND event.origin_scope_type = 'company' AND event.origin_scope_id = p_company::text
                      AND event.producer_cell = 'crm' AND event.routing_scope = 'intra_account'
                      AND event.actor_type = 'human' AND event.actor_id = p_actor AND event.active_role_id = p_role
                      AND event.event_type = p_kind AND event.stream_key = p_stream AND event.revision = p_revision
                      AND event.payload_jcs @> p_payload
                      AND NOT EXISTS (
                          SELECT FROM unnest(p_consumers) AS consumer(name)
                          WHERE NOT EXISTS (
                              SELECT FROM integration.deliveries AS delivery
                              WHERE delivery.created_at = event.created_at AND delivery.event_created_at = event.created_at
                                AND delivery.event_id = event.event_id AND delivery.consumer_name = consumer.name
                                AND delivery.stream_key = event.stream_key AND delivery.stream_seq = event.stream_seq
                          )
                      )
                );
            END;
            REVOKE ALL ON FUNCTION integration.has_current_crm_publication_v1(uuid, uuid, uuid, uuid, text, text, bigint, jsonb, text[]) FROM PUBLIC;
            GRANT USAGE ON SCHEMA integration TO crm_core_owner;
            GRANT EXECUTE ON FUNCTION integration.has_current_crm_publication_v1(uuid, uuid, uuid, uuid, text, text, bigint, jsonb, text[]) TO crm_core_owner;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION integration.has_current_crm_publication_v1(uuid, uuid, uuid, uuid, text, text, bigint, jsonb, text[]);
            REVOKE USAGE ON SCHEMA integration FROM crm_core_owner;
            SQL);
    }
};
