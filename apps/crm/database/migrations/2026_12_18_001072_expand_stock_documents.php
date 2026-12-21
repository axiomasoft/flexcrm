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
    protected function targetSchema(): string { return 'commerce'; }
    protected function allowedDatabasePattern(): string { return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/'; }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
CREATE TABLE commerce.stock_documents (
 company_id uuid NOT NULL, id uuid NOT NULL DEFAULT uuidv7(), store_id uuid NOT NULL,
 source_location_id uuid NOT NULL, target_location_id uuid, number text NOT NULL CHECK (length(btrim(number)) BETWEEN 1 AND 64),
 kind text NOT NULL CHECK (kind IN ('receipt','transfer','count','writeoff','reversal')),
 state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft','posting','in_transit','posted','reversed','uncertain','cancelled')),
 occurred_at timestamptz NOT NULL CHECK (isfinite(occurred_at)), source_ref text, reversed_document_id uuid,
 operation_id uuid NOT NULL, dispatch_operation_id uuid, receive_operation_id uuid,
 dispatch_state text CHECK (dispatch_state IN ('pending','confirmed','uncertain','failed')),
 receive_state text CHECK (receive_state IN ('pending','confirmed','uncertain','failed')),
 dispatched_at timestamptz, received_at timestamptz, reversal_reason text, posted_at timestamptz,
 created_at timestamptz NOT NULL DEFAULT clock_timestamp(), version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
 updated_at timestamptz NOT NULL DEFAULT clock_timestamp(), PRIMARY KEY (company_id,id), UNIQUE(company_id,store_id,id), UNIQUE(company_id,store_id,number),
 UNIQUE(company_id,operation_id), UNIQUE(company_id,dispatch_operation_id), UNIQUE(company_id,receive_operation_id),
 FOREIGN KEY(company_id,store_id,reversed_document_id) REFERENCES commerce.stock_documents(company_id,store_id,id),
 CHECK ((kind='reversal')=(reversed_document_id IS NOT NULL)), CHECK (id IS DISTINCT FROM reversed_document_id),
 CHECK ((state IN ('posted','reversed'))=(posted_at IS NOT NULL)), CHECK (target_location_id IS NULL OR target_location_id<>source_location_id),
 CHECK ((kind='transfer' AND target_location_id IS NOT NULL) OR kind='reversal' OR (kind<>'transfer' AND target_location_id IS NULL)),
 CHECK (kind<>'reversal' OR COALESCE(char_length(btrim(reversal_reason)) BETWEEN 1 AND 2000,false)),
 CHECK ((dispatch_state IS NULL)=(dispatch_operation_id IS NULL)), CHECK ((receive_state IS NULL)=(receive_operation_id IS NULL)),
 CHECK (dispatch_operation_id IS NULL OR dispatch_operation_id IS DISTINCT FROM receive_operation_id),
 CHECK ((dispatched_at IS NOT NULL)=(dispatch_state IS NOT DISTINCT FROM 'confirmed')),
 CHECK ((received_at IS NOT NULL)=(receive_state IS NOT DISTINCT FROM 'confirmed')),
 CHECK (state<>'in_transit' OR (kind='transfer' AND dispatched_at IS NOT NULL AND received_at IS NULL)),
 CHECK (receive_state IS NULL OR (kind='transfer' AND dispatched_at IS NOT NULL)), CHECK (kind<>'transfer' OR state NOT IN ('posted','reversed') OR received_at IS NOT NULL)
);
CREATE UNIQUE INDEX stock_documents_one_active_reversal ON commerce.stock_documents(company_id,store_id,reversed_document_id) WHERE kind='reversal' AND state IN ('posting','in_transit','posted','uncertain');
CREATE INDEX stock_documents_journal_idx ON commerce.stock_documents(company_id,store_id,state,occurred_at DESC,id DESC);
CREATE TABLE commerce.stock_document_lines (
 company_id uuid NOT NULL, id uuid NOT NULL DEFAULT uuidv7(), document_id uuid NOT NULL, line_no integer NOT NULL CHECK(line_no>0),
 item_id uuid NOT NULL, from_location_id uuid, to_location_id uuid, unit varchar(16) NOT NULL CHECK(length(btrim(unit))>0),
 quantity_units bigint NOT NULL CHECK(quantity_units>=0), expected_on_hand bigint CHECK(expected_on_hand>=0), transfer_id uuid, movement_id bigint CHECK(movement_id>0),
 receipt_ref text, state text NOT NULL DEFAULT 'draft' CHECK(state IN ('draft','intent','applied','uncertain','compensated','failed')),
 operation_id uuid NOT NULL, created_at timestamptz NOT NULL DEFAULT clock_timestamp(), version bigint NOT NULL DEFAULT 1 CHECK(version>0), updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 PRIMARY KEY(company_id,id), UNIQUE(company_id,document_id,line_no), UNIQUE(company_id,operation_id), FOREIGN KEY(company_id,document_id) REFERENCES commerce.stock_documents(company_id,id),
 CHECK(from_location_id IS NOT NULL OR to_location_id IS NOT NULL), CHECK(from_location_id IS DISTINCT FROM to_location_id), CHECK(quantity_units>0 OR expected_on_hand IS NOT NULL), CHECK(num_nonnulls(transfer_id,movement_id)<=1), CHECK(state NOT IN ('applied','compensated') OR receipt_ref IS NOT NULL)
);
CREATE INDEX stock_document_lines_item_idx ON commerce.stock_document_lines(company_id,item_id,document_id);
ALTER TABLE commerce.stock_documents ENABLE ROW LEVEL SECURITY;
ALTER TABLE commerce.stock_documents FORCE ROW LEVEL SECURITY;
ALTER TABLE commerce.stock_document_lines ENABLE ROW LEVEL SECURITY;
ALTER TABLE commerce.stock_document_lines FORCE ROW LEVEL SECURITY;
GRANT SELECT,INSERT,UPDATE ON commerce.stock_documents,commerce.stock_document_lines TO crm_core_runtime,crm_core_worker;
CREATE POLICY stock_documents_scope ON commerce.stock_documents FOR ALL TO crm_core_runtime,crm_core_worker USING (company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid) AND company_id=ANY((SELECT COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),''),'{}')::uuid[])::uuid[])) WITH CHECK (company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid));
CREATE POLICY stock_document_lines_scope ON commerce.stock_document_lines FOR ALL TO crm_core_runtime,crm_core_worker USING (company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid) AND company_id=ANY((SELECT COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),''),'{}')::uuid[])::uuid[])) WITH CHECK (company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid));
SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared('DROP TABLE IF EXISTS commerce.stock_document_lines, commerce.stock_documents');
    }
};
