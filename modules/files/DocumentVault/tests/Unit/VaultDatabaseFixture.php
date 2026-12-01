<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests;

use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\FlexCrmKeyManagementPort;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use PHPUnit\Framework\TestCase;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Drive\Schema\DriveSchema;
use Vaulter\Media\Schema\MediaSchema;
use Vaulter\Schema\KernelSchema;

final class VaultDatabaseFixture
{
    public const DRIVE = '0194f3a0-0005-7000-8000-000000000005';
    public const NODE = '0194f3a0-0005-7000-8000-000000000006';
    public const FILE = '0194f3a0-0005-7000-8000-000000000007';
    public const REVISION = '0194f3a0-0005-7000-8000-000000000008';
    public const BLOB = '0194f3a0-0005-7000-8000-000000000009';

    /** @param callable(Application, Connection): void $test */
    public static function run(TestCase $testCase, callable $test): void
    {
        $app = require dirname(__DIR__, 5).'/apps/files/bootstrap/app.php';
        try {
            $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app): void {
                $config = $app->make('config');
                $config->set('database.connections.pgsql', [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                    'foreign_key_constraints' => true,
                ]);
                $config->set('vaulter-drive.scan.mode', 'off');
                $config->set('vaulter-drive.scan.required', false);
            });
            $app->make(Kernel::class)->bootstrap();
            $app->instance(FlexCrmKeyManagementPort::class, new FlexCrmKeyManagementPort(
                FilesTestScope::ROLE,
                [FilesTestScope::ROLE => random_bytes(32)],
            ));
            $app->instance(TenantResolver::class, new class implements TenantResolver {
                public function current(): string
                {
                    return FilesTestScope::COMPANY;
                }
            });
            $db = $app->make('db')->connection('pgsql');
            $app->make(MediaSchema::class)->create('blobs');
            $driveSchema = $app->make(DriveSchema::class);
            foreach (['drives', 'nodes', 'files', 'file_revisions', 'file_revision_blobs', 'scan_policy_states', 'scan_evidence', 'upload_sessions'] as $table) {
                $driveSchema->create($table);
            }
            $app->make(KernelSchema::class)->create('idempotency_keys');
            $db->statement("ATTACH DATABASE ':memory:' AS files");
            $db->statement('CREATE TABLE files.v_idempotency_keys AS SELECT * FROM v_idempotency_keys WHERE 0');
            self::seedFile($db);
            $test($app, $db);
        } finally {
            $app->flush();
            HandleExceptions::flushState($testCase);
        }
    }

    private static function seedFile(Connection $db): void
    {
        $tenant = ['tenant_id' => FilesTestScope::COMPANY];
        $sha256 = hash('sha256', 'fixture');
        $db->table('v_drives')->insert($tenant + [
            'id' => self::DRIVE, 'profile' => 'default', 'owner_id' => FilesTestScope::ACTOR,
            'owner_type' => 'user', 'name' => 'Fixture', 'disk' => 'vaulter_s3',
        ]);
        $db->table('v_nodes')->insert($tenant + [
            'id' => self::NODE, 'drive_id' => self::DRIVE, 'profile' => 'default',
            'kind' => 'file', 'name' => 'fixture.txt', 'name_key' => 'fixture.txt',
        ]);
        $db->table('v_blobs')->insert($tenant + [
            'id' => self::BLOB, 'sha256' => $sha256, 'size_bytes' => 7, 'disk' => 'vaulter_s3',
            'scope_key' => 'tenant:'.FilesTestScope::COMPANY, 'storage_key' => 'fixture/key',
            'storage_version' => 'fixture-version', 'status' => 'committed',
        ]);
        $db->table('v_files')->insert($tenant + ['id' => self::FILE, 'node_id' => self::NODE]);
        $db->table('v_file_revisions')->insert($tenant + [
            'id' => self::REVISION, 'file_id' => self::FILE, 'number' => 1, 'blob_id' => self::BLOB,
            'sha256' => $sha256, 'size_bytes' => 7, 'original_name' => 'fixture.txt', 'status' => 'committed',
            'scan_status' => 'clean', 'committed_at' => '2026-05-01 00:00:00',
        ]);
        $db->table('v_file_revision_blobs')->insert(['file_revision_id' => self::REVISION, 'blob_id' => self::BLOB]);
    }
}
