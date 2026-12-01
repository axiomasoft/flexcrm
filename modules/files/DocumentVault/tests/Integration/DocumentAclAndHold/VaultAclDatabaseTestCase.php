<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexChassis\Testing\ServiceComponentTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use RuntimeException;

abstract class VaultAclDatabaseTestCase extends ServiceComponentTestCase
{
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

    /** @return array{drive: string, root: string} */
    protected static function seedDrive(Connection $db, string $company, string $profile = 'company', string $ownerType = 'org_company', ?string $owner = null): array
    {
        $drive = (string) Str::uuid7();
        $root = (string) Str::uuid7();
        $db->table('files.v_drives')->insert([
            'id' => $drive, 'tenant_id' => $company, 'profile' => $profile, 'owner_type' => $ownerType,
            'owner_id' => $owner ?? $company, 'name' => 'Vault ACL fixture', 'root_node_id' => $root,
        ]);
        self::seedNode($db, $company, $drive, $root, null, 'folder', $profile);

        return ['drive' => $drive, 'root' => $root];
    }

    protected static function seedNode(Connection $db, string $company, string $drive, string $id, ?string $parent, string $kind = 'folder', string $profile = 'company', bool $trashed = false): void
    {
        $db->table('files.v_nodes')->insert([
            'id' => $id, 'tenant_id' => $company, 'drive_id' => $drive, 'parent_id' => $parent,
            'profile' => $profile, 'kind' => $kind, 'name' => $id, 'name_key' => $id,
            'trash_root_id' => $trashed ? $id : null, 'trashed_at' => $trashed ? now() : null,
        ]);
    }
}
