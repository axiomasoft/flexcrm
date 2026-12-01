<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use Illuminate\Support\Facades\DB;

final class AuditPolicies
{
    private const SERVICE = 'comms_social_runtime, comms_social_worker';
    private const WORKER = 'comms_social_worker';
    private const MAINTENANCE = 'comms_social_maintenance';
    private const ACCOUNT = "(SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
    private const ACTOR = "(SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL";
    private const ROLE = "(SELECT NULLIF(current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL";
    private const COMPANY = "(SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)";
    private const VISIBLE = "(SELECT NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[])";
    private const MODE = "(SELECT NULLIF(current_setting('flexcrm.company_mode', true), ''))";
    private const DENY = 'false AND '.self::ACCOUNT;

    public function install(): void
    {
        $tables = [
            'sys_audit_log', 'sys_audit_append_receipts', 'sys_audit_encryption_intents', 'audit_merkle_roots',
            'sys_audit_seal_intent', 'audit_merkle_members', 'sys_audit_archive_intents',
            'sys_audit_archive_manifest', 'sys_erasure_certificates',
        ];
        $system = self::ACCOUNT.' AND '.self::MODE." = 'system'";
        $workerTables = ['sys_audit_log', 'audit_merkle_roots', 'sys_audit_seal_intent', 'audit_merkle_members', 'sys_audit_archive_manifest', 'sys_erasure_certificates'];
        $workerInsertTables = ['audit_merkle_roots', 'sys_audit_seal_intent', 'audit_merkle_members', 'sys_audit_archive_manifest'];

        foreach ($tables as $table) {
            $qualified = 'audit.'.$table;
            DB::unprepared("ALTER TABLE {$qualified} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$qualified} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON {$qualified} FROM PUBLIC, ".self::SERVICE.', '.self::MAINTENANCE);
            $this->policy($qualified, 'maintenance_read', 'SELECT', self::MAINTENANCE, $system);
            DB::unprepared("GRANT SELECT ON {$qualified} TO ".self::MAINTENANCE);
            if ($table !== 'sys_audit_log') {
                $this->policy($qualified, 'maintenance_insert', 'INSERT', self::MAINTENANCE, $system);
                DB::unprepared("GRANT INSERT ON {$qualified} TO ".self::MAINTENANCE);
            }
            if (in_array($table, $workerTables, true)) {
                $this->policy($qualified, 'worker_system_read', 'SELECT', self::WORKER, $system);
                DB::unprepared("GRANT SELECT ON {$qualified} TO ".self::WORKER);
            }
            if (in_array($table, $workerInsertTables, true)) {
                $this->policy($qualified, 'worker_system_insert', 'INSERT', self::WORKER, $system);
                DB::unprepared("GRANT INSERT ON {$qualified} TO ".self::WORKER);
            }
            if ($table !== 'sys_audit_seal_intent') {
                $this->denyWrite($qualified, 'UPDATE');
                $this->denyWrite($qualified, 'DELETE');
                DB::unprepared("REVOKE UPDATE, DELETE, TRUNCATE ON {$qualified} FROM ".self::SERVICE.', '.self::MAINTENANCE.', PUBLIC');
            }
        }

        $this->installScopedPolicies();
        $this->installOutboxPolicies();
        $this->installWirePolicies();
    }

    private function installScopedPolicies(): void
    {
        $system = self::ACCOUNT.' AND '.self::MODE." = 'system'";
        $identity = self::ACCOUNT.' AND '.self::ACTOR.' AND '.self::ROLE;
        $holding = "company_id IS NULL AND ".self::MODE." = 'holding_all'";
        $visible = '(company_id = ANY ('.self::VISIBLE.') OR ('.$holding.'))';
        $active = '(company_id = '.self::COMPANY.' AND company_id = ANY ('.self::VISIBLE.') OR ('.$holding.'))';

        foreach (['sys_audit_log', 'audit_merkle_members', 'sys_erasure_certificates'] as $table) {
            $this->policy('audit.'.$table, 'scoped_read', 'SELECT', self::SERVICE, $identity.' AND '.$visible);
            DB::unprepared("GRANT SELECT ON audit.{$table} TO ".self::SERVICE);
        }
        foreach (['sys_audit_log', 'sys_audit_append_receipts', 'sys_audit_encryption_intents', 'sys_erasure_certificates'] as $table) {
            $qualified = 'audit.'.$table;
            $this->policy($qualified, 'scoped_insert', 'INSERT', self::SERVICE, $identity.' AND '.$active);
            $this->policy($qualified, 'worker_insert', 'INSERT', self::WORKER, $system.' AND company_id IS NOT DISTINCT FROM '.self::COMPANY);
            DB::unprepared("GRANT INSERT ON {$qualified} TO ".self::SERVICE);
            if (!in_array($table, ['sys_audit_log', 'sys_erasure_certificates'], true)) {
                // Receipt lookup is limited to the exact active scope, including for system delivery.
                $this->policy($qualified, 'receipt_read', 'SELECT', self::SERVICE, $identity.' AND '.$active);
                $this->policy($qualified, 'worker_receipt_read', 'SELECT', self::WORKER, $system.' AND company_id IS NOT DISTINCT FROM '.self::COMPANY);
                DB::unprepared("GRANT SELECT ON {$qualified} TO ".self::SERVICE);
            }
        }

        $this->policy('audit.audit_merkle_roots', 'proof_read', 'SELECT', self::SERVICE,
            $identity.' AND EXISTS (SELECT 1 FROM audit.audit_merkle_members m WHERE m.seal_seq = audit_merkle_roots.seal_seq)');
        $sealingRoles = self::MAINTENANCE.', '.self::WORKER;
        DB::unprepared('GRANT UPDATE (signature) ON audit.sys_audit_seal_intent TO '.$sealingRoles);
        DB::unprepared("CREATE POLICY audit_sign ON audit.sys_audit_seal_intent FOR UPDATE TO {$sealingRoles} USING ({$system}) WITH CHECK ({$system})");
        $this->policy('audit.sys_audit_seal_intent', 'finish', 'DELETE', $sealingRoles, $system);
        DB::unprepared('GRANT SELECT ON audit.audit_merkle_roots TO '.self::SERVICE);
        DB::unprepared('GRANT USAGE ON SEQUENCE audit.sys_audit_log_seq_seq TO '.self::SERVICE);
        DB::unprepared('GRANT USAGE ON SEQUENCE audit.audit_merkle_roots_seal_seq_seq TO '.$sealingRoles);
        DB::unprepared('GRANT DELETE ON audit.sys_audit_seal_intent TO '.$sealingRoles);
    }

    private function installOutboxPolicies(): void
    {
        $account = "account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid)";
        $system = $account.' AND '.self::MODE." = 'system'";
        foreach (['sys_audit_outbox_pending', 'sys_audit_transport_state'] as $table) {
            DB::unprepared("ALTER TABLE audit.{$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE audit.{$table} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON audit.{$table} FROM PUBLIC, ".self::SERVICE.', '.self::MAINTENANCE);
        }
        $this->policy('audit.sys_audit_outbox_pending', 'stage_outbox', 'INSERT', self::SERVICE, $account);
        $this->policy('audit.sys_audit_outbox_pending', 'read_outbox', 'SELECT', self::SERVICE, $account);
        $this->policy('audit.sys_audit_outbox_pending', 'settle_outbox', 'DELETE', self::WORKER, $system);
        $this->policy('audit.sys_audit_transport_state', 'read_transport', 'SELECT', self::SERVICE, $account);
        $this->policy('audit.sys_audit_transport_state', 'observe_transport', 'INSERT', self::WORKER, $system);
        DB::unprepared("CREATE POLICY audit_lock_outbox ON audit.sys_audit_outbox_pending FOR UPDATE TO comms_social_worker USING ({$system}) WITH CHECK (false);
            CREATE POLICY audit_update_transport ON audit.sys_audit_transport_state FOR UPDATE TO comms_social_worker USING ({$system}) WITH CHECK ({$system});");
        $this->denyWrite('audit.sys_audit_transport_state', 'DELETE');
        DB::unprepared('GRANT SELECT, INSERT ON audit.sys_audit_outbox_pending TO '.self::SERVICE.';
            GRANT DELETE, UPDATE (event_id) ON audit.sys_audit_outbox_pending TO comms_social_worker;
            GRANT SELECT ON audit.sys_audit_transport_state TO '.self::SERVICE.';
            GRANT INSERT, UPDATE ON audit.sys_audit_transport_state TO comms_social_worker;');
    }

    private function installWirePolicies(): void
    {
        $account = "account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid)";
        $system = $account.' AND '.self::MODE." = 'system'";
        DB::unprepared("DROP POLICY IF EXISTS wire_account_isolation ON audit.sys_audit_wire_commands;
            REVOKE ALL ON audit.sys_audit_wire_commands FROM PUBLIC, ".self::SERVICE.', '.self::MAINTENANCE.';
            GRANT SELECT, INSERT, UPDATE (idempotency_key) ON audit.sys_audit_wire_commands TO comms_social_runtime;
            GRANT SELECT ON audit.sys_audit_wire_commands TO '.self::MAINTENANCE.';');
        $this->policy('audit.sys_audit_wire_commands', 'wire_read', 'SELECT', 'comms_social_runtime', $account);
        $this->policy('audit.sys_audit_wire_commands', 'wire_maintenance_read', 'SELECT', self::MAINTENANCE, $system);
        $this->policy('audit.sys_audit_wire_commands', 'wire_insert', 'INSERT', 'comms_social_runtime', $account);
        DB::unprepared("CREATE POLICY audit_wire_lock ON audit.sys_audit_wire_commands FOR UPDATE TO comms_social_runtime USING ({$account}) WITH CHECK (false)");
        $this->denyWrite('audit.sys_audit_wire_commands', 'DELETE');
    }

    private function denyWrite(string $table, string $command): void
    {
        $suffix = strtolower($command);
        $withCheck = $command === 'UPDATE' ? ' WITH CHECK (false)' : '';
        DB::unprepared("CREATE POLICY audit_deny_{$suffix} ON {$table} FOR {$command} TO PUBLIC USING (".self::DENY."){$withCheck}");
    }

    private function policy(string $table, string $name, string $command, string $roles, string $predicate): void
    {
        $clause = $command === 'INSERT' ? 'WITH CHECK' : 'USING';
        DB::unprepared("CREATE POLICY audit_{$name} ON {$table} FOR {$command} TO {$roles} {$clause} ({$predicate})");
    }
}
