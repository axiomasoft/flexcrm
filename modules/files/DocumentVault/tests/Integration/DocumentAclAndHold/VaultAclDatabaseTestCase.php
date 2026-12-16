<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexChassis\Testing\ServiceComponentTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

require_once __DIR__.'/SeedsVaultDrive.php';

abstract class VaultAclDatabaseTestCase extends ServiceComponentTestCase
{
    use SeedsVaultDrive;

    protected function workerConnection(): Connection
    {
        $password = getenv('FILES_WORKER_TEST_PASSWORD') ?: throw new RuntimeException('A test worker credential is required.');
        $config = $this->app->make('config');
        $config->set('database.connections.pgsql.url', null);
        $config->set('database.connections.pgsql.username', 'office_files_worker');
        $config->set('database.connections.pgsql.password', $password);
        $manager = $this->app->make(DatabaseManager::class);
        $manager->purge('pgsql');

        return $manager->connection('pgsql');
    }
}
