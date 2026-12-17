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
            CREATE FUNCTION integration.member_removal_confirmed_v1(p_account uuid, p_user uuid, p_epoch bigint, p_allocation uuid)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
                SELECT EXISTS (
                    SELECT FROM integration.effects e
                    JOIN integration.carrier_intents r ON r.account_id = e.account_id AND r.scope_id = e.scope_id
                        AND r.idempotency_key = (e.result_json->>'operation') || ':revoke'
                    JOIN integration.carrier_intents s ON s.account_id = e.account_id AND s.scope_id = e.scope_id
                        AND s.idempotency_key = (e.result_json->>'operation') || ':release'
                    WHERE e.account_id = p_account AND p_account::text = current_setting('flexcrm.account_id', true)
                      AND e.result_json->>'origin' = 'scoped'
                      AND e.effect_kind = 'org.member.deactivation' AND e.status = 'completed'
                      AND e.idempotency_key = p_user::text || ':' || p_epoch::text
                      AND r.intent_kind = 'cp.identity.revoke_membership' AND s.intent_kind = 'cp.quotas.release_seat'
                      AND r.state = 'completed' AND s.state = 'completed'
                      AND r.operation_id::text = e.result_json->>'revoke_id' AND r.input_digest = e.result_json->>'revoke_digest'
                      AND s.operation_id::text = e.result_json->>'release_id' AND s.input_digest = e.result_json->>'release_digest'
                      AND r.payload_jcs#>>'{input,identity_id}' = p_user::text
                      AND s.payload_jcs#>>'{input,seat_holder_id}' = p_user::text
                      AND s.payload_jcs#>>'{input,allocation_ref}' IS NOT DISTINCT FROM p_allocation::text
                      AND r.remote_receipt_json->>'operation_id' = r.operation_id::text
                      AND s.remote_receipt_json->>'operation_id' = s.operation_id::text
                      AND r.remote_receipt_json->>'outcome' = 'applied' AND s.remote_receipt_json->>'outcome' = 'applied'
                )
            $$;
            REVOKE ALL ON FUNCTION integration.member_removal_confirmed_v1(uuid, uuid, bigint, uuid) FROM PUBLIC;
            CREATE FUNCTION integration.invitation_generation_confirmed_v1(p_account uuid, p_invitation uuid, p_generation text)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
                SELECT EXISTS (SELECT FROM integration.effects a
                    WHERE a.account_id = p_account AND p_account::text = current_setting('flexcrm.account_id', true)
                      AND a.scope_id::text = current_setting('flexcrm.company_id', true)
                      AND a.effect_kind = 'org.invitation.address' AND a.status = 'completed'
                      AND a.result_json->>'invitation' = p_invitation::text
                      AND a.result_json->>'generation' = p_generation)
            $$;
            REVOKE ALL ON FUNCTION integration.invitation_generation_confirmed_v1(uuid, uuid, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION integration.invitation_generation_confirmed_v1(uuid, uuid, text) TO crm_core_owner;
            GRANT USAGE ON SCHEMA integration TO crm_core_owner;
            GRANT EXECUTE ON FUNCTION integration.member_removal_confirmed_v1(uuid, uuid, bigint, uuid) TO crm_core_owner;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Retain the receipt reader until all CRM consumers have retired.');
    }
};
