<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Unit\Provisioning;

use FlexCrm\Modules\Provisioning\Domain\Migrations\ManifestValidator;
use InvalidArgumentException;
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
        $manifestPaths = array_column($manifest['migrations'], 'path');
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
