<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'messenger';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'messenger_owner';
    }

    protected function targetSchema(): string
    {
        return 'messenger';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            DO $compat$
            DECLARE constraint_name text;
            BEGIN
                SELECT conname INTO STRICT constraint_name FROM pg_catalog.pg_constraint
                WHERE conrelid = 'messenger.attachment_intents'::regclass AND contype = 'c'
                  AND pg_catalog.pg_get_constraintdef(oid) LIKE '%scan_definitions%';
                EXECUTE format('ALTER TABLE messenger.attachment_intents DROP CONSTRAINT %I', constraint_name);
            END
            $compat$;
            ALTER TABLE messenger.attachment_intents
                ALTER COLUMN channel_id DROP NOT NULL,
                ALTER COLUMN sha256 DROP NOT NULL,
                ALTER COLUMN mime DROP NOT NULL,
                ALTER COLUMN size_bytes DROP NOT NULL,
                ADD COLUMN entity_channel_id uuid,
                ADD COLUMN node_id uuid,
                ADD COLUMN link_mode text,
                ADD COLUMN revision_kind text,
                ADD COLUMN revision_id uuid,
                ADD COLUMN pointer_ref uuid,
                ADD COLUMN retention_receipt uuid,
                ADD COLUMN binding_role_id uuid,
                ADD CONSTRAINT attachment_intents_channel_xor CHECK (num_nonnulls(channel_id, entity_channel_id) = 1),
                ADD CONSTRAINT attachment_intents_entity_channel_fk FOREIGN KEY (company_id, entity_channel_id)
                    REFERENCES messenger.entity_channels(company_id, chatom_channel_id),
                ADD CONSTRAINT attachment_intents_reference_shape CHECK (
                    (node_id IS NULL AND entity_channel_id IS NULL AND num_nonnulls(link_mode, revision_kind,
                        revision_id, pointer_ref, retention_receipt, binding_role_id) = 0
                        AND num_nonnulls(sha256, mime, size_bytes) = 3
                        AND ((state IN ('clean', 'quarantined')) = (pointer IS NOT NULL AND scan_definitions IS NOT NULL)))
                    OR (node_id IS NOT NULL AND company_id IS NOT NULL AND binding_role_id IS NOT NULL AND NOT is_voice
                        AND num_nonnulls(sha256, mime, size_bytes, pointer, scan_definitions) = 0
                        AND state IN ('submitting', 'uncertain', 'clean') AND ((state = 'clean') = (pointer_ref IS NOT NULL))
                        AND ((link_mode IS NOT DISTINCT FROM 'live' AND num_nonnulls(revision_kind, revision_id, retention_receipt) = 0)
                            OR (link_mode IS NOT DISTINCT FROM 'pin' AND revision_id IS NOT NULL
                                AND ((state = 'clean' AND revision_kind IS NOT NULL AND revision_kind IN ('file','document')
                                    AND retention_receipt IS NOT NULL)
                                    OR (state <> 'clean' AND revision_kind IS NULL AND retention_receipt IS NULL)))))
                );
            CREATE INDEX attachment_intents_entity_message_idx ON messenger.attachment_intents
                (company_id, entity_channel_id, message_id) WHERE entity_channel_id IS NOT NULL;
            DO $entity$
            DECLARE
                binding_scope text := $scope$
                    (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                    AND entity_channel_id = (SELECT NULLIF(pg_catalog.current_setting('messenger.entity_attachment_channel', true), '')::uuid)
                    AND EXISTS (SELECT FROM messenger.entity_channels e WHERE e.company_id = attachment_intents.company_id
                        AND e.chatom_channel_id = attachment_intents.entity_channel_id AND e.status = 'active')
                    AND EXISTS (SELECT FROM messenger.chatom_ent_messages m WHERE m.channel_id = attachment_intents.entity_channel_id
                        AND m.id = attachment_intents.message_id AND m.deleted_at IS NULL AND m.status IN ('sent','delivered','read'))
                $scope$;
                self_actor text := 'actor_id = (SELECT NULLIF(pg_catalog.current_setting(''flexcrm.actor_id'', true), '''')::uuid)';
            BEGIN
                EXECUTE format('CREATE POLICY entity_attachment_read ON messenger.attachment_intents FOR SELECT TO messenger_runtime
                    USING ((%s) AND (state = ''clean'' OR %s))', binding_scope, self_actor);
                EXECUTE format('CREATE POLICY entity_attachment_insert ON messenger.attachment_intents FOR INSERT TO messenger_runtime
                    WITH CHECK ((%s) AND %s)', binding_scope, self_actor);
                EXECUTE format('CREATE POLICY entity_attachment_update ON messenger.attachment_intents FOR UPDATE TO messenger_runtime
                    USING ((%s) AND %s) WITH CHECK ((%s) AND %s)', binding_scope, self_actor, binding_scope, self_actor);
            END
            $entity$;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Expanded rows and retention receipts must survive rollback to the old reader.
    }
};
