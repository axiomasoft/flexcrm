<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E5.2 (ADR-N28, CF-15) — replaces the eternal `is_revoked` flag of entity discussion bindings with the
 * reversible 4-state machine and adds the `read_only_merged` channel mode.
 *
 * - `entity_subscriptions` (per-user discussion binding): `binding_state` (`active | suspended_by_role |
 *   suspended_by_seat | revoked`) + monotonic `last_acl_version`; `is_revoked = true -> revoked`,
 *   `is_revoked = false -> active`, then `is_revoked` is dropped.
 * - `entity_channels` (entity <-> chat binding): `channel_mode` (`normal | read_only_merged`) +
 *   `merged_into_entity_type` / `merged_into_entity_id` populated by `core.entity.merged.v1`.
 *
 * The `msg_*` security_invoker compatibility views created by the 2026_12_02 rename freeze their column list,
 * so they are dropped and recreated around the ALTERs with their exact ACL preserved. Existing 4+4 InitPlan
 * policies on both tables (messenger_owner owned, runtime + maintenance contours) are untouched; the data move runs
 * with a transaction-scoped NO FORCE window because the owner role has no runtime policy of its own.
 */
return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'messenger';
    }

    public function ddlPhase(): string
    {
        return 'contract';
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
            DO $$
            DECLARE
                v_sub text := CASE WHEN pg_catalog.to_regclass('messenger.entity_subscriptions') IS NOT NULL
                    THEN 'entity_subscriptions' ELSE 'msg_entity_subscriptions' END;
                v_ch text := CASE WHEN pg_catalog.to_regclass('messenger.entity_channels') IS NOT NULL
                    THEN 'entity_channels' ELSE 'msg_entity_channels' END;
                v_sub_view_acl aclitem[];
                v_ch_view_acl aclitem[];
                v_sub_view boolean := false;
                v_ch_view boolean := false;
                v_priv record;
            BEGIN
                -- 1. Detach the frozen security_invoker compatibility views (keep their ACL for re-grant).
                SELECT true, c.relacl INTO v_sub_view, v_sub_view_acl
                  FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = 'messenger' AND c.relname = 'msg_entity_subscriptions' AND c.relkind = 'v';
                SELECT true, c.relacl INTO v_ch_view, v_ch_view_acl
                  FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = 'messenger' AND c.relname = 'msg_entity_channels' AND c.relkind = 'v';
                IF coalesce(v_sub_view, false) THEN
                    EXECUTE 'DROP VIEW messenger.msg_entity_subscriptions';
                END IF;
                IF coalesce(v_ch_view, false) THEN
                    EXECUTE 'DROP VIEW messenger.msg_entity_channels';
                END IF;

                -- 2. Per-user binding: reversible 4-state machine + monotonic ACL version fence.
                EXECUTE pg_catalog.format(
                    'ALTER TABLE messenger.%I ADD COLUMN IF NOT EXISTS binding_state text NOT NULL DEFAULT %L', v_sub, 'active');
                EXECUTE pg_catalog.format(
                    'ALTER TABLE messenger.%I ADD COLUMN IF NOT EXISTS last_acl_version bigint NOT NULL DEFAULT 0', v_sub);
                IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_constraint
                               WHERE conname = 'chk_entity_subscriptions_binding_state'
                                 AND conrelid = pg_catalog.format('messenger.%I', v_sub)::regclass) THEN
                    EXECUTE pg_catalog.format(
                        'ALTER TABLE messenger.%I ADD CONSTRAINT chk_entity_subscriptions_binding_state CHECK (binding_state IN (%L, %L, %L, %L))',
                        v_sub, 'active', 'suspended_by_role', 'suspended_by_seat', 'revoked');
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_constraint
                               WHERE conname = 'chk_entity_subscriptions_last_acl_version'
                                 AND conrelid = pg_catalog.format('messenger.%I', v_sub)::regclass) THEN
                    EXECUTE pg_catalog.format(
                        'ALTER TABLE messenger.%I ADD CONSTRAINT chk_entity_subscriptions_last_acl_version CHECK (last_acl_version >= 0)', v_sub);
                END IF;

                IF EXISTS (SELECT 1 FROM pg_catalog.pg_attribute
                           WHERE attrelid = pg_catalog.format('messenger.%I', v_sub)::regclass
                             AND attname = 'is_revoked' AND NOT attisdropped) THEN
                    -- Drop the legacy is_revoked trigger before backfilling and dropping the column.
                    EXECUTE pg_catalog.format('DROP TRIGGER IF EXISTS realtime_from_entity_revoke ON messenger.%I', v_sub);
                    -- The owner has no runtime policy; open a transaction-scoped NO FORCE window for the data move only.
                    EXECUTE pg_catalog.format('ALTER TABLE messenger.%I NO FORCE ROW LEVEL SECURITY', v_sub);
                    EXECUTE pg_catalog.format(
                        'UPDATE messenger.%I SET binding_state = CASE WHEN is_revoked THEN %L ELSE %L END, '
                        'is_following = (is_following AND NOT is_revoked)',
                        v_sub, 'revoked', 'active');
                    EXECUTE pg_catalog.format('ALTER TABLE messenger.%I FORCE ROW LEVEL SECURITY', v_sub);
                    EXECUTE 'DROP INDEX IF EXISTS messenger.idx_msg_entity_subs_unread_badge';
                    EXECUTE pg_catalog.format('ALTER TABLE messenger.%I DROP COLUMN is_revoked', v_sub);
                END IF;

                EXECUTE pg_catalog.format('DROP TRIGGER IF EXISTS realtime_from_entity_revoke ON messenger.%I', v_sub);
                EXECUTE $fn_ddl$
                    CREATE OR REPLACE FUNCTION messenger.stage_realtime_entity_revoke_v1() RETURNS trigger
                    LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
                    DECLARE
                        scope_company uuid := coalesce(NEW.company_id, NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid);
                    BEGIN
                        IF (TG_OP = 'UPDATE' AND OLD.binding_state <> 'active') THEN
                            RETURN NEW;
                        END IF;
                        INSERT INTO messenger.msg_realtime_publish_intents
                            (account_id, company_id, source_event_id, recipient_id, disposition, event_name, expires_at)
                        VALUES (NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid, scope_company,
                            pg_catalog.uuidv7(), NEW.user_id, 'clear', 'comms.session.revoked', 'infinity');
                        RETURN NEW;
                    END $fn$;
                $fn_ddl$;
                EXECUTE pg_catalog.format(
                    'CREATE TRIGGER realtime_from_entity_revoke AFTER INSERT OR UPDATE OF binding_state ON messenger.%I '
                    'FOR EACH ROW WHEN (NEW.binding_state <> %L) EXECUTE FUNCTION messenger.stage_realtime_entity_revoke_v1()',
                    v_sub, 'active');

                EXECUTE pg_catalog.format(
                    'CREATE INDEX IF NOT EXISTS idx_msg_entity_subs_unread_badge ON messenger.%I (company_id, user_id) '
                    'INCLUDE (chatom_channel_id, last_read_seq, unread_mentions_count, notification_level) '
                    'WHERE is_following = true AND binding_state = %L', v_sub, 'active');
                EXECUTE pg_catalog.format(
                    'CREATE INDEX IF NOT EXISTS idx_msg_entity_subs_binding_state ON messenger.%I '
                    '(company_id, chatom_channel_id, binding_state) INCLUDE (user_id, last_acl_version)', v_sub);

                -- 3. Entity <-> chat binding: read_only_merged channel mode (CF-15, no history transfer).
                EXECUTE pg_catalog.format(
                    'ALTER TABLE messenger.%I ADD COLUMN IF NOT EXISTS channel_mode text NOT NULL DEFAULT %L', v_ch, 'normal');
                EXECUTE pg_catalog.format(
                    'ALTER TABLE messenger.%I ADD COLUMN IF NOT EXISTS merged_into_entity_type text NULL', v_ch);
                EXECUTE pg_catalog.format(
                    'ALTER TABLE messenger.%I ADD COLUMN IF NOT EXISTS merged_into_entity_id uuid NULL', v_ch);
                IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_constraint
                               WHERE conname = 'chk_entity_channels_channel_mode'
                                 AND conrelid = pg_catalog.format('messenger.%I', v_ch)::regclass) THEN
                    EXECUTE pg_catalog.format(
                        'ALTER TABLE messenger.%I ADD CONSTRAINT chk_entity_channels_channel_mode CHECK ('
                        '(channel_mode = %L AND merged_into_entity_type IS NULL AND merged_into_entity_id IS NULL) OR '
                        '(channel_mode = %L AND merged_into_entity_type IS NOT NULL AND merged_into_entity_id IS NOT NULL))',
                        v_ch, 'normal', 'read_only_merged');
                END IF;

                -- 4. Recreate compatibility views with the new column set and the preserved grants.
                IF coalesce(v_sub_view, false) THEN
                    EXECUTE pg_catalog.format(
                        'CREATE VIEW messenger.msg_entity_subscriptions WITH (security_invoker = true) AS SELECT * FROM messenger.%I', v_sub);
                    EXECUTE 'ALTER VIEW messenger.msg_entity_subscriptions OWNER TO messenger_owner';
                    EXECUTE 'REVOKE ALL ON TABLE messenger.msg_entity_subscriptions FROM PUBLIC';
                    IF v_sub_view_acl IS NOT NULL THEN
                        FOR v_priv IN
                            SELECT r.rolname AS grantee, e.privilege_type
                              FROM pg_catalog.aclexplode(v_sub_view_acl) e
                              JOIN pg_catalog.pg_roles r ON r.oid = e.grantee
                             WHERE e.grantee <> 0 AND r.rolname <> 'messenger_owner'
                        LOOP
                            EXECUTE pg_catalog.format('GRANT %s ON TABLE messenger.msg_entity_subscriptions TO %I',
                                v_priv.privilege_type, v_priv.grantee);
                        END LOOP;
                    END IF;
                END IF;
                IF coalesce(v_ch_view, false) THEN
                    EXECUTE pg_catalog.format(
                        'CREATE VIEW messenger.msg_entity_channels WITH (security_invoker = true) AS SELECT * FROM messenger.%I', v_ch);
                    EXECUTE 'ALTER VIEW messenger.msg_entity_channels OWNER TO messenger_owner';
                    EXECUTE 'REVOKE ALL ON TABLE messenger.msg_entity_channels FROM PUBLIC';
                    IF v_ch_view_acl IS NOT NULL THEN
                        FOR v_priv IN
                            SELECT r.rolname AS grantee, e.privilege_type
                              FROM pg_catalog.aclexplode(v_ch_view_acl) e
                              JOIN pg_catalog.pg_roles r ON r.oid = e.grantee
                             WHERE e.grantee <> 0 AND r.rolname <> 'messenger_owner'
                        LOOP
                            EXECUTE pg_catalog.format('GRANT %s ON TABLE messenger.msg_entity_channels TO %I',
                                v_priv.privilege_type, v_priv.grantee);
                        END LOOP;
                    END IF;
                END IF;
            END $$;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DO $$
            DECLARE
                v_sub text := CASE WHEN pg_catalog.to_regclass('messenger.entity_subscriptions') IS NOT NULL
                    THEN 'entity_subscriptions' ELSE 'msg_entity_subscriptions' END;
                v_ch text := CASE WHEN pg_catalog.to_regclass('messenger.entity_channels') IS NOT NULL
                    THEN 'entity_channels' ELSE 'msg_entity_channels' END;
                v_sub_view_acl aclitem[];
                v_ch_view_acl aclitem[];
                v_sub_view boolean := false;
                v_ch_view boolean := false;
                v_priv record;
            BEGIN
                SELECT true, c.relacl INTO v_sub_view, v_sub_view_acl
                  FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = 'messenger' AND c.relname = 'msg_entity_subscriptions' AND c.relkind = 'v';
                SELECT true, c.relacl INTO v_ch_view, v_ch_view_acl
                  FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = 'messenger' AND c.relname = 'msg_entity_channels' AND c.relkind = 'v';
                IF coalesce(v_sub_view, false) THEN
                    EXECUTE 'DROP VIEW messenger.msg_entity_subscriptions';
                END IF;
                IF coalesce(v_ch_view, false) THEN
                    EXECUTE 'DROP VIEW messenger.msg_entity_channels';
                END IF;

                EXECUTE pg_catalog.format('DROP TRIGGER IF EXISTS realtime_from_entity_revoke ON messenger.%I', v_sub);
                EXECUTE pg_catalog.format(
                    'ALTER TABLE messenger.%I ADD COLUMN IF NOT EXISTS is_revoked boolean NOT NULL DEFAULT false', v_sub);
                EXECUTE pg_catalog.format('ALTER TABLE messenger.%I NO FORCE ROW LEVEL SECURITY', v_sub);
                -- Suspensions are reversible and therefore collapse to "not revoked" in the legacy model.
                EXECUTE pg_catalog.format('UPDATE messenger.%I SET is_revoked = (binding_state = %L)', v_sub, 'revoked');
                EXECUTE pg_catalog.format('ALTER TABLE messenger.%I FORCE ROW LEVEL SECURITY', v_sub);
                EXECUTE 'DROP INDEX IF EXISTS messenger.idx_msg_entity_subs_binding_state';
                EXECUTE 'DROP INDEX IF EXISTS messenger.idx_msg_entity_subs_unread_badge';
                EXECUTE pg_catalog.format('ALTER TABLE messenger.%I DROP COLUMN IF EXISTS binding_state', v_sub);
                EXECUTE pg_catalog.format('ALTER TABLE messenger.%I DROP COLUMN IF EXISTS last_acl_version', v_sub);
                EXECUTE $fn_ddl$
                    CREATE OR REPLACE FUNCTION messenger.stage_realtime_entity_revoke_v1() RETURNS trigger
                    LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $fn$
                    DECLARE
                        scope_company uuid := coalesce(NEW.company_id, NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid);
                    BEGIN
                        IF (TG_OP = 'UPDATE' AND OLD.is_revoked) THEN
                            RETURN NEW;
                        END IF;
                        INSERT INTO messenger.msg_realtime_publish_intents
                            (account_id, company_id, source_event_id, recipient_id, disposition, event_name, expires_at)
                        VALUES (NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid, scope_company,
                            pg_catalog.uuidv7(), NEW.user_id, 'clear', 'comms.session.revoked', 'infinity');
                        RETURN NEW;
                    END $fn$;
                $fn_ddl$;
                EXECUTE pg_catalog.format(
                    'CREATE TRIGGER realtime_from_entity_revoke AFTER INSERT OR UPDATE OF is_revoked ON messenger.%I '
                    'FOR EACH ROW WHEN (NEW.is_revoked) EXECUTE FUNCTION messenger.stage_realtime_entity_revoke_v1()',
                    v_sub);
                EXECUTE pg_catalog.format(
                    'CREATE INDEX IF NOT EXISTS idx_msg_entity_subs_unread_badge ON messenger.%I (company_id, user_id) '
                    'INCLUDE (chatom_channel_id, last_read_seq, unread_mentions_count, notification_level) '
                    'WHERE is_following = true AND is_revoked = false', v_sub);

                EXECUTE pg_catalog.format('ALTER TABLE messenger.%I DROP CONSTRAINT IF EXISTS chk_entity_channels_channel_mode', v_ch);
                EXECUTE pg_catalog.format('ALTER TABLE messenger.%I DROP COLUMN IF EXISTS merged_into_entity_id', v_ch);
                EXECUTE pg_catalog.format('ALTER TABLE messenger.%I DROP COLUMN IF EXISTS merged_into_entity_type', v_ch);
                EXECUTE pg_catalog.format('ALTER TABLE messenger.%I DROP COLUMN IF EXISTS channel_mode', v_ch);

                IF coalesce(v_sub_view, false) THEN
                    EXECUTE pg_catalog.format(
                        'CREATE VIEW messenger.msg_entity_subscriptions WITH (security_invoker = true) AS SELECT * FROM messenger.%I', v_sub);
                    EXECUTE 'ALTER VIEW messenger.msg_entity_subscriptions OWNER TO messenger_owner';
                    EXECUTE 'REVOKE ALL ON TABLE messenger.msg_entity_subscriptions FROM PUBLIC';
                    IF v_sub_view_acl IS NOT NULL THEN
                        FOR v_priv IN
                            SELECT r.rolname AS grantee, e.privilege_type
                              FROM pg_catalog.aclexplode(v_sub_view_acl) e
                              JOIN pg_catalog.pg_roles r ON r.oid = e.grantee
                             WHERE e.grantee <> 0 AND r.rolname <> 'messenger_owner'
                        LOOP
                            EXECUTE pg_catalog.format('GRANT %s ON TABLE messenger.msg_entity_subscriptions TO %I',
                                v_priv.privilege_type, v_priv.grantee);
                        END LOOP;
                    END IF;
                END IF;
                IF coalesce(v_ch_view, false) THEN
                    EXECUTE pg_catalog.format(
                        'CREATE VIEW messenger.msg_entity_channels WITH (security_invoker = true) AS SELECT * FROM messenger.%I', v_ch);
                    EXECUTE 'ALTER VIEW messenger.msg_entity_channels OWNER TO messenger_owner';
                    EXECUTE 'REVOKE ALL ON TABLE messenger.msg_entity_channels FROM PUBLIC';
                    IF v_ch_view_acl IS NOT NULL THEN
                        FOR v_priv IN
                            SELECT r.rolname AS grantee, e.privilege_type
                              FROM pg_catalog.aclexplode(v_ch_view_acl) e
                              JOIN pg_catalog.pg_roles r ON r.oid = e.grantee
                             WHERE e.grantee <> 0 AND r.rolname <> 'messenger_owner'
                        LOOP
                            EXECUTE pg_catalog.format('GRANT %s ON TABLE messenger.msg_entity_channels TO %I',
                                v_priv.privilege_type, v_priv.grantee);
                        END LOOP;
                    END IF;
                END IF;
            END $$;
            SQL);
    }
};
