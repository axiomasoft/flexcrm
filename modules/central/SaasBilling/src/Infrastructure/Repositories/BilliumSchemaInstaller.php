<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Repositories;

use Billium\Core\Database\BilliumSchemaSetProvider;
use Billium\Core\Database\ExecutionSchemaSetProvider;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migration;
use RuntimeException;

final readonly class BilliumSchemaInstaller
{
    public function __construct(private DatabaseManager $databases) {}

    /** @param list<Migration> $migrations */
    public function install(Connection $db, array $migrations): void
    {
        $this->enter($db);
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS billing AUTHORIZATION cp_owner;
            REVOKE ALL ON SCHEMA billing FROM PUBLIC;
            GRANT USAGE ON SCHEMA billing TO cp_runtime, cp_worker, cp_maintenance;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA billing
                REVOKE ALL ON TABLES FROM PUBLIC, cp_runtime, cp_worker, cp_maintenance;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA billing
                REVOKE ALL ON SEQUENCES FROM PUBLIC, cp_runtime, cp_worker, cp_maintenance;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA billing
                REVOKE ALL ON FUNCTIONS FROM cp_runtime, cp_worker, cp_maintenance;
            SQL);
        if ($db->scalar("SELECT pg_catalog.pg_get_userbyid(nspowner) = 'cp_owner' FROM pg_catalog.pg_namespace WHERE nspname = 'billing'") !== true
            || $this->databases->connection('billing')->getConfig('username') !== 'cp_runtime') {
            throw new RuntimeException('Billium installation requires cp_owner schema ownership and the cp_runtime billing connection.');
        }

        $this->databases->usingConnection($db->getName(), static function () use ($migrations, $db): void {
            foreach ($migrations as $migration) {
                if ($migration->getConnection() !== null) {
                    throw new RuntimeException('Unexpected Billium migration connection or transaction mode.');
                }
                $migration->up();
            }
            if (count($migrations) === 29) {
                // The M1 private-package pin predates Billium PR-2.
                BilliumDocumentDeliverySchema::install($db);
            }
            BilliumRlsPolicies::apply($db);
            RuntimeGrants::mirrorVendorGrantsToWorker($db);
            RuntimeGrants::apply($db);
        });
    }

    public function remove(Connection $db): void
    {
        $this->enter($db);
        $tables = array_merge(...array_values(BilliumRlsPolicies::groups()));
        $db->statement('DROP TABLE '.implode(', ', array_map(static fn (string $table): string => 'billing.'.$table, $tables)));
        $signatures = $db->select(<<<'SQL'
            SELECT pg_catalog.format('%I.%I(%s)', n.nspname, p.proname, pg_catalog.pg_get_function_identity_arguments(p.oid)) AS signature
              FROM pg_catalog.pg_proc p
              JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = 'billing' AND left(p.proname, 8) = 'billium_' AND p.prokind = 'f'
             ORDER BY p.proname, p.oid
            SQL);
        if ($signatures !== []) {
            $db->statement('DROP FUNCTION '.implode(', ', array_column($signatures, 'signature')));
        }
    }

    /** @return list<Migration> */
    public function loadMigrations(): array
    {
        $sets = [...(new BilliumSchemaSetProvider())->sets(), ...(new ExecutionSchemaSetProvider())->sets()];
        $files = [];
        foreach ($sets as $set) {
            foreach (glob($set->path.'/*.php') ?: [] as $file) {
                $name = basename($file);
                if (isset($files[$name])) {
                    throw new RuntimeException('Duplicate Billium schema migration '.$name);
                }
                $files[$name] = $file;
            }
        }
        $delivery = '2026_12_02_600005_extend_document_types_and_delivery_tracking.php';
        if (count($sets) !== 8 || count($files) !== (isset($files[$delivery]) ? 30 : 29)) {
            throw new RuntimeException('Unrecognized Billium production migration set.');
        }
        ksort($files, SORT_STRING);

        return array_values(array_map(static function (string $file): Migration {
            $migration = require $file;
            if (!$migration instanceof Migration || !$migration->withinTransaction) {
                throw new RuntimeException('Unexpected Billium migration type or transaction mode.');
            }

            return $migration;
        }, $files));
    }

    private function enter(Connection $db): void
    {
        if ($db->pretending() || $db->transactionLevel() !== 1 || $db->getDriverName() !== 'pgsql'
            || $db->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ?
                    AND pg_catalog.current_setting('server_version_num')::integer / 10000 = 19
                    AND session_user = 'cp_migrator'
                    AND pg_catalog.pg_has_role(session_user, 'cp_owner', 'MEMBER')
                    AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
                SQL, [$db->getDatabaseName()], false) !== true) {
            throw new RuntimeException('Billium schema changes require a root PostgreSQL 19 control-plane migration as cp_migrator.');
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = billing, ext, pg_temp;
            SQL);
    }
}
