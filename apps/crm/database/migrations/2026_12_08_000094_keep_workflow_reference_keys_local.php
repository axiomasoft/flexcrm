<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    /** The primary keys are the complete cross-module contract. */
    private const array WORKFLOW_KEYS = [
        'definitions' => 'workflow_definition_keys',
        'instances' => 'workflow_instance_keys',
    ];

    /** Child, nullable ID, referenced workflow relation, existing FK, deletion behavior. */
    private const array REFERENCES = [
        ['custom_entities', 'default_proc_def_id', 'definitions', 'proc_custom_entities_company_id_default_proc_def_id_fkey', ''],
        ['entity_stages', 'on_enter_proc_def_id', 'definitions', 'proc_entity_stages_company_id_on_enter_proc_def_id_fkey', ''],
        ['legacy_proc_records', 'active_proc_inst_id', 'instances', 'proc_records_company_id_active_proc_inst_id_fkey', 'ON DELETE SET NULL (active_proc_inst_id)'],
    ];

    public function cell(): string
    {
        return 'crm';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'smart_process';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $this->lockRelations($db);
        foreach (self::WORKFLOW_KEYS as $parent => $keys) {
            // The temporary policy lets the NOLOGIN owner backfill every key under FORCE RLS.
            // Creation and removal share the lock and transaction with the FK replacement.
            $db->unprepared(<<<SQL
                CREATE TABLE smart_process.{$keys} (
                    company_id uuid NOT NULL, id uuid NOT NULL,
                    PRIMARY KEY (company_id, id)
                );
                REVOKE ALL ON smart_process.{$keys} FROM PUBLIC, crm_core_runtime, crm_core_worker,
                    crm_core_maintenance, flexcrm_archiver, flexcrm_replicator;
                CREATE POLICY project_existing_keys ON workflows.{$parent} FOR SELECT TO crm_core_owner USING (true);
                INSERT INTO smart_process.{$keys} (company_id, id) SELECT company_id, id FROM workflows.{$parent};
                DROP POLICY project_existing_keys ON workflows.{$parent};
                ALTER TABLE smart_process.{$keys} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE smart_process.{$keys} FORCE ROW LEVEL SECURITY;
                CREATE POLICY project_trigger_keys ON smart_process.{$keys} FOR ALL TO crm_core_owner, crm_core_maintenance
                    USING ((SELECT pg_catalog.pg_trigger_depth()) > 0) WITH CHECK ((SELECT pg_catalog.pg_trigger_depth()) > 0);

                CREATE FUNCTION smart_process.sync_{$keys}() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS \$\$
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        INSERT INTO smart_process.{$keys} (company_id, id) VALUES (NEW.company_id, NEW.id);
                    ELSIF TG_OP = 'UPDATE' THEN
                        UPDATE smart_process.{$keys} SET company_id = NEW.company_id, id = NEW.id
                            WHERE company_id = OLD.company_id AND id = OLD.id;
                    ELSIF TG_OP = 'DELETE' THEN
                        DELETE FROM smart_process.{$keys} WHERE company_id = OLD.company_id AND id = OLD.id;
                    ELSE
                        DELETE FROM smart_process.{$keys};
                    END IF;
                    RETURN NULL;
                END;
                \$\$;
                REVOKE ALL ON FUNCTION smart_process.sync_{$keys}() FROM PUBLIC;
                CREATE TRIGGER sync_reference_keys AFTER INSERT OR UPDATE OF company_id, id OR DELETE ON workflows.{$parent}
                    FOR EACH ROW EXECUTE FUNCTION smart_process.sync_{$keys}();
                CREATE TRIGGER clear_reference_keys AFTER TRUNCATE ON workflows.{$parent}
                    FOR EACH STATEMENT EXECUTE FUNCTION smart_process.sync_{$keys}();
                SQL);
        }
        $this->replaceConstraints($db, true);
        $db->statement('ALTER FUNCTION views.is_saved_view_owner(uuid,uuid,uuid) SET search_path = pg_catalog, pg_temp');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $this->lockRelations($db);
        $this->replaceConstraints($db, false);
        foreach (self::WORKFLOW_KEYS as $parent => $keys) {
            $db->unprepared(<<<SQL
                DROP TRIGGER sync_reference_keys ON workflows.{$parent};
                DROP TRIGGER clear_reference_keys ON workflows.{$parent};
                DROP FUNCTION smart_process.sync_{$keys}();
                DROP TABLE smart_process.{$keys};
                SQL);
        }
    }

    private function lockRelations(ConnectionInterface $db): void
    {
        $db->statement('LOCK TABLE workflows.definitions, workflows.instances, smart_process.custom_entities,
            smart_process.entity_stages, smart_process.legacy_proc_records IN SHARE ROW EXCLUSIVE MODE NOWAIT');
    }

    private function replaceConstraints(ConnectionInterface $db, bool $local): void
    {
        foreach (self::REFERENCES as [$child, $column, $parent, $constraint, $onDelete]) {
            $referenced = $local ? 'smart_process.'.self::WORKFLOW_KEYS[$parent] : 'workflows.'.$parent;
            $db->statement("ALTER TABLE smart_process.{$child} DROP CONSTRAINT {$constraint},
                ADD CONSTRAINT {$constraint} FOREIGN KEY (company_id, {$column}) REFERENCES {$referenced}(company_id, id) {$onDelete}");
        }
    }
};
