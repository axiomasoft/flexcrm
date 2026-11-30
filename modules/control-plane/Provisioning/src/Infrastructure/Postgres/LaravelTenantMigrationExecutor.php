<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/**
 * Executes ordered first-party Laravel tenant migrations against a direct `:5432`
 * PostgreSQL staging connection under the owning cell role.
 */
final class LaravelTenantMigrationExecutor
{
    /**
     * @param  list<string>  $files
     */
    public static function run(PDO $pdo, string $database, string $cell, array $files): void
    {
        $manager = DB::getFacadeRoot();
        $default = $manager->getDefaultConnection();
        $config = config('database.connections.tenant_direct');

        try {
            config(['database.connections.tenant_direct' => [
                'driver' => 'pgsql',
                'database' => $database,
                'name' => 'tenant_direct',
                'prefix' => '',
            ]]);
            $manager->purge('tenant_direct');
            $manager->setDefaultConnection('tenant_direct');
            $connection = $manager->connection('tenant_direct');
            $connection->setPdo($pdo)->setReadPdo($pdo);
            $connection->setReconnector(static function (): never {
                throw new RuntimeException('A failed migration connection cannot reconnect under different credentials.');
            });

            $roleStmt = $pdo->prepare("SELECT pg_catalog.set_config('role', ?, false)");
            $roleStmt->execute([$cell.'_owner']);

            foreach ($files as $file) {
                $migration = require $file;
                if (!$migration instanceof Migration || !in_array($migration->getConnection(), [null, 'tenant_direct'], true)) {
                    throw new RuntimeException("Invalid Laravel tenant migration {$file}.");
                }
                if ($migration->withinTransaction) {
                    $connection->transaction(static function () use ($migration): void {
                        $migration->up();
                    });
                } else {
                    $migration->up();
                }
            }
        } finally {
            $manager->purge('tenant_direct');
            config(['database.connections.tenant_direct' => $config]);
            $manager->setDefaultConnection($default);
        }
    }
}
