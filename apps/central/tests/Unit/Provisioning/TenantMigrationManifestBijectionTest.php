<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Unit\Provisioning;

use FlexCrm\Modules\Provisioning\Domain\Migrations\ManifestValidator;
use FlexCrm\Modules\Provisioning\Infrastructure\Migrations\LaravelTenantMigrationExecutor;
use FlexCrm\Modules\Provisioning\Infrastructure\Migrations\TemplateMigrationWorkers;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TenantMigrationManifestBijectionTest extends TestCase
{
    public function test_manifest_matches_schema_bijection_dag_order_and_sha256_checksums(): void
    {
        $root = dirname(__DIR__, 5);
        $schemaPath = $root.'/architecture/schemas/tenant-migrations.schema.json';
        $manifestPath = $root.'/architecture/manifests/tenant-migrations.json';

        self::assertFileExists($schemaPath);
        self::assertFileExists($manifestPath);

        $schema = json_decode((string) file_get_contents($schemaPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema']);

        $validator = new ManifestValidator();
        $manifest = $validator->validateFromWorkspace($root);

        self::assertSame(1, $manifest['schema_version']);
        self::assertSame(19, $manifest['target_pg_major']);
        self::assertSame(['schema' => 'meta', 'table' => 'schema_migrations'], $manifest['tracking_table']);
        self::assertSame(ManifestValidator::CANONICAL_PHASES, $manifest['phases']);
        self::assertCount(5, $manifest['role_contours']);
        self::assertGreaterThanOrEqual(52, count($manifest['migrations']));

        $diskFiles = $validator->discoverTenantMigrationFiles($root);
        $manifestPaths = [];
        foreach ($manifest['migrations'] as $entry) {
            array_push($manifestPaths, ...array_keys(ManifestValidator::migrationSources($entry)));
        }
        sort($manifestPaths, SORT_STRING);
        self::assertSame($diskFiles, $manifestPaths);

        foreach ($manifest['migrations'] as $entry) {
            self::assertStringStartsNotWith('apps/central/', $entry['path']);
            self::assertSame(
                hash_file('sha256', $root.'/'.$entry['path']),
                $entry['checksum_sha256'],
                'Checksum drift for '.$entry['migration_id'],
            );
        }
    }

    public function test_a_revision_cannot_accept_a_checksum_without_its_original_bytes(): void
    {
        $root = dirname(__DIR__, 5);
        $validator = new ManifestValidator();
        $manifest = $validator->validateFromWorkspace($root);
        $index = array_search(51, array_column($manifest['migrations'], 'seq'), true);
        $sources = ManifestValidator::migrationSources($manifest['migrations'][$index]);
        $original = 'apps/crm/database/migrations/2026_12_02_000001_rename_crm_tables_and_add_security_invoker_views.php';
        self::assertSame('f677b04f4ec1ed8f7572dd5d09f81bd7d7d3113474885f08c6ae36e00de419c5', $sources[$original]);
        self::assertSame(hash_file('sha256', $root.'/'.$original), $sources[$original]);
        self::assertSame($manifest['migrations'][$index]['path'], array_key_last($sources));

        $manifest['migrations'][$index]['previous_checksums_sha256'][0] = str_repeat('0', 64);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Checksum drift');
        $validator->validate($manifest, $root);
    }

    #[DataProvider('invalidWorkerAssignments')]
    public function test_worker_rejects_a_foreign_cell_database_or_unregistered_range_before_connecting(
        string $database, string $cell, int $first, int $last, string $error,
    ): void {
        $root = dirname(__DIR__, 5);
        $manifest = (new ManifestValidator())->validateFromWorkspace($root);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($error);

        (new LaravelTenantMigrationExecutor())->executePending(
            static fn () => self::fail('An invalid assignment opened a database connection.'),
            $database, $manifest, $root, templateBatch: ['cell' => $cell, 'first' => $first, 'last' => $last],
        );
    }

    /** @return iterable<string, array{string, string, int, int, string}> */
    public static function invalidWorkerAssignments(): iterable
    {
        yield 'published template' => ['template_flexcrm_v31', 'crm', 1, 1, 'staging database'];
        yield 'unrelated cell' => ['template_flexcrm_v31_build', 'files', 1, 1, 'different cell'];
        yield 'mixed owners' => ['template_flexcrm_v31_build', 'crm', 1, 2, 'different cell'];
        yield 'unregistered sequence' => ['template_flexcrm_v31_build', 'crm', 99999, 99999, 'not registered'];
    }

    public function test_only_assigned_credentials_reach_each_worker_via_stdin(): void
    {
        $manifest = (new ManifestValidator())->validateFromWorkspace(dirname(__DIR__, 5));
        $manifest['migrations'] = array_slice($manifest['migrations'], 0, 3);
        $workspace = sys_get_temp_dir().'/template-workers-'.bin2hex(random_bytes(6));
        $bin = $workspace.'/modules/central/Provisioning/bin';
        mkdir($bin, 0700, true);
        $script = $bin.'/apply-template-migrations.php';
        file_put_contents($script, <<<'PHP'
            <?php
            $request = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $roles = ['crm' => 'crm_core_migrator', 'feed' => 'feed_migrator'];
            $role = $roles[$request['cell']];
            if (count($argv) !== 1 || getenv('DB_USERNAME') !== $role || $request['password'] !== $role.'-isolated'
                || getenv('FLEXCRM_PHP_MEMORY_LIMIT') !== '160M' || getenv('PHP_MEMORY_LIMIT') !== '256M'
                || getenv('FLEXCRM_TEMPLATE_SIGNING_SECRET_KEY') !== false
                || getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_MIGRATOR') !== false
                || getenv('FLEXCRM_DB_PASSWORD_FEED_MIGRATOR') !== false || getenv('DB_PASSWORD') !== false
                || ($request['cell'] === 'feed' && [$request['first'], $request['last']] !== [2, 3])) {
                exit(1);
            }
            echo $request['last'] - $request['first'] + 1;
            PHP);
        $env = [
            'FLEXCRM_DB_PASSWORD_CRM_CORE_MIGRATOR' => 'crm_core_migrator-isolated',
            'FLEXCRM_DB_PASSWORD_FEED_MIGRATOR' => 'feed_migrator-isolated',
            'FLEXCRM_TEMPLATE_SIGNING_SECRET_KEY' => 'parent-only',
            'FLEXCRM_PHP_MEMORY_LIMIT' => '160M',
            'PHP_MEMORY_LIMIT' => '256M',
            'DB_PASSWORD' => 'dba-only',
        ];
        $previous = [];
        try {
            foreach ($env as $key => $value) {
                $previous[$key] = getenv($key);
                putenv($key.'='.$value);
            }
            $workers = new TemplateMigrationWorkers($workspace, 'architecture/manifests/tenant-migrations.json', 'localhost', '1', 'disable');
            self::assertSame(3, $workers->apply('template_flexcrm_v31_build', $manifest));
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key.'='.$value);
            }
            unlink($script);
            foreach ([$bin, dirname($bin), dirname($bin, 2), dirname($bin, 3), $workspace] as $dir) {
                rmdir($dir);
            }
        }
    }

    public function test_validator_rejects_inverted_dependency_sequence_order(): void
    {
        $root = dirname(__DIR__, 5);
        $validator = new ManifestValidator();
        $manifest = $validator->validateFromWorkspace($root);
        $manifest['migrations'][0]['depends_on'] = [$manifest['migrations'][1]['migration_id']];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('DAG ordering violation');
        $validator->validate($manifest, $root);
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('invalidWaves')]
    public function test_rollout_waves_require_the_previous_terminal_migration_and_ordered_phases(
        int $migrationOffset,
        array $changes,
        string $violation,
    ): void {
        $root = dirname(__DIR__, 5);
        $validator = new ManifestValidator();
        $manifest = $validator->validateFromWorkspace($root);
        $waves = array_map(static fn (array $entry): int => $entry['wave'] ?? 1, $manifest['migrations']);
        $waveStart = array_search(2, $waves, true);
        self::assertIsInt($waveStart);
        $index = $waveStart + $migrationOffset;
        $manifest['migrations'][$index] = array_replace($manifest['migrations'][$index], $changes);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($violation);
        $validator->validate($manifest, $root);
    }

    /** @return iterable<string, array{int, array<string, mixed>, string}> */
    public static function invalidWaves(): iterable
    {
        yield 'missing terminal dependency' => [0, [
            'depends_on' => ['feed:2026_01_01_000002_integration_schema_installer'],
        ], 'must depend on the final migration'];
        yield 'skipped wave' => [0, ['wave' => 3], 'waves cannot regress or skip'];
        yield 'return to an earlier wave' => [1, ['wave' => 1], 'waves cannot regress or skip'];
        yield 'phase regression within a wave' => [1, ['phase' => 'bootstrap_meta'], 'Phase regression'];
    }

    public function test_validator_rejects_foreign_schema_ownership_violation(): void
    {
        $root = dirname(__DIR__, 5);
        $validator = new ManifestValidator();
        $manifest = $validator->validateFromWorkspace($root);
        // Assign `files` schema to a `crm` migration
        $manifest['migrations'][3]['target_schemas'] = ['files'];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Schema ownership violation');
        $validator->validate($manifest, $root);
    }

    public function test_validator_rejects_checksum_drift_and_control_plane_paths(): void
    {
        $root = dirname(__DIR__, 5);
        $validator = new ManifestValidator();
        $manifest = $validator->validateFromWorkspace($root);
        $manifest['migrations'][0]['checksum_sha256'] = str_repeat('0', 64);

        try {
            $validator->validate($manifest, $root);
            self::fail('Expected checksum drift failure.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Checksum drift', $e->getMessage());
        }

        $manifest2 = $validator->validateFromWorkspace($root);
        $manifest2['migrations'][0]['path'] = 'apps/central/database/migrations/2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php';
        $manifest2['migrations'][0]['checksum_sha256'] = (string) hash_file('sha256', $root.'/'.$manifest2['migrations'][0]['path']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Control-plane migration');
        $validator->validate($manifest2, $root, checkDiskBijection: false);
    }

    public function test_validator_enforces_schema_duplicate_deps_and_path_allowlist_without_bijection(): void
    {
        $root = dirname(__DIR__, 5);
        $validator = new ManifestValidator();

        $dupDepsManifest = $validator->validateFromWorkspace($root);
        $depId = $dupDepsManifest['migrations'][0]['migration_id'];
        $dupDepsManifest['migrations'][1]['depends_on'] = [$depId, $depId];

        try {
            $validator->validate($dupDepsManifest, $root, checkDiskBijection: false);
            self::fail('Expected duplicate dependency rejection.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Duplicate dependency', $e->getMessage());
        }

        $badPathManifest = $validator->validateFromWorkspace($root);
        $badPathManifest['migrations'][0]['path'] = 'tools/bin/db';

        try {
            $validator->validate($badPathManifest, $root, checkDiskBijection: false);
            self::fail('Expected path allowlist rejection.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('allowlist', $e->getMessage());
        }

        $extraPropManifest = $validator->validateFromWorkspace($root);
        $extraPropManifest['unexpected_root_prop'] = true;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unexpected top-level manifest property');
        $validator->validate($extraPropManifest, $root, checkDiskBijection: false);
    }
}
