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
    protected function targetSchema(): string { return 'crm'; }
    protected function allowedDatabasePattern(): string { return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/'; }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION crm.read_commerce_order_return_v1(
    p_account_id uuid, p_company_id uuid, p_order_id uuid, p_return_request_ref uuid,
    p_stage text, p_return_id uuid, p_digest text, p_operation_id uuid,
    p_incarnation text, p_generation text
) RETURNS TABLE (
    operation_id uuid, state text, return_id uuid, next_check_at timestamptz, error_code text
)
LANGUAGE plpgsql SECURITY DEFINER STABLE
SET search_path = pg_catalog, crm, pg_temp
AS $return$
DECLARE
    request_key text;
    stage_key text;
    saved crm.operation_intents%ROWTYPE;
BEGIN
    PERFORM crm.assert_operation_intent_scope_v1(
        p_account_id, p_company_id, p_incarnation, p_generation, 'crm_core_runtime'
    );
    IF NULLIF(current_setting('flexcrm.actor_id', true), '') IS NULL THEN
        RAISE EXCEPTION 'commerce_return_actor_required' USING ERRCODE = '42501';
    END IF;
    IF p_order_id IS NULL OR p_return_request_ref IS NULL OR p_stage IS NULL
        OR p_stage NOT IN ('request', 'receive')
        OR (p_stage = 'receive') IS DISTINCT FROM (p_return_id IS NOT NULL)
        OR (p_digest IS NULL AND p_operation_id IS NULL)
        OR (p_digest IS NOT NULL AND p_digest COLLATE "C" !~ '^jcs-sha256-v1:[0-9a-f]{64}$') THEN
        RAISE EXCEPTION 'invalid_commerce_return_lookup' USING ERRCODE = '22023';
    END IF;

    -- The trusted Commerce coordinator has already authorized this order and
    -- action. Restrict its projection to the exact kind, subject, ref and stage.
    request_key := 'return:v1:' || encode(sha256(convert_to(format(
        'request:%s:%s:%s:%s', p_account_id, p_company_id, p_order_id, p_return_request_ref
    ), 'UTF8')), 'hex');
    IF p_stage = 'receive' THEN
        IF NOT EXISTS (
            SELECT 1 FROM crm.operation_intents AS i
            WHERE i.account_id = p_account_id AND i.company_id = p_company_id
              AND i.kind = 'commerce.order.inventory' AND i.subject_id = p_order_id
              AND i.idem_key = request_key AND i.payload->>'returnStage' = 'request'
              AND i.payload->>'returnRequestRef' = p_return_request_ref::text
              AND i.state = 'succeeded' AND i.result_ref = p_return_id
        ) THEN
            RETURN;
        END IF;
        stage_key := 'return:v1:' || encode(sha256(convert_to(format(
            'receive:%s:%s:%s:%s', p_account_id, p_company_id, p_order_id, p_return_id
        ), 'UTF8')), 'hex');
    ELSE
        stage_key := request_key;
    END IF;

    SELECT i.* INTO saved FROM crm.operation_intents AS i
    WHERE i.account_id = p_account_id AND i.company_id = p_company_id
      AND i.kind = 'commerce.order.inventory' AND i.subject_id = p_order_id
      AND i.idem_key = stage_key AND i.payload->>'returnStage' = p_stage
      AND i.payload->>'returnRequestRef' = p_return_request_ref::text
      AND (p_return_id IS NULL OR i.payload->>'returnId' = p_return_id::text)
      AND (p_operation_id IS NULL OR i.operation_id = p_operation_id);
    IF NOT FOUND THEN
        RETURN;
    END IF;
    IF p_digest IS NOT NULL AND saved.input_digest IS DISTINCT FROM p_digest THEN
        RAISE EXCEPTION 'commerce_return_digest_mismatch' USING ERRCODE = 'P0001';
    END IF;

    RETURN QUERY SELECT saved.operation_id, saved.state,
        CASE WHEN saved.state = 'succeeded' THEN saved.result_ref END,
        CASE WHEN saved.state IN ('pending', 'uncertain') THEN GREATEST(saved.available_at, saved.lease_until) END,
        saved.error_code;
END
$return$;

REVOKE ALL ON FUNCTION crm.read_commerce_order_return_v1(
    uuid, uuid, uuid, uuid, text, uuid, text, uuid, text, text
) FROM PUBLIC, crm_core_worker;
GRANT EXECUTE ON FUNCTION crm.read_commerce_order_return_v1(
    uuid, uuid, uuid, uuid, text, uuid, text, uuid, text, text
) TO crm_core_runtime;
SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared('DROP FUNCTION IF EXISTS crm.read_commerce_order_return_v1(uuid, uuid, uuid, uuid, text, uuid, text, uuid, text, text)');
    }
};
