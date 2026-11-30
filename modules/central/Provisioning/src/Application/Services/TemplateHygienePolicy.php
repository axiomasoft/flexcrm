<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Services;

use InvalidArgumentException;
use RuntimeException;

/**
 * Enforces S21 migration hygiene, V1-V8 verification completeness, and Golden Template input bounds.
 */
final class TemplateHygienePolicy
{
    /** @var list<string> */
    private const array VENDOR_MIGRATION_PATTERNS = [
        '~(?:^|/)(?:vendor/(?:axiomasoft|knowkit|agentools)/|\.private(?:-vendor)?/)~i',
    ];

    /** @var list<string> */
    private const array REQUIRED_GATES = ['V1', 'V2', 'V3', 'V4', 'V5', 'V6', 'V7', 'V8'];

    public function assertVersion(int $version): void
    {
        if ($version < 1) {
            throw new InvalidArgumentException("Template version must be >= 1; got {$version}.");
        }
    }

    /**
     * @param  list<string>  $migratorPaths
     * @param  list<array<string, mixed>>  $orderedMigrations
     */
    public function assertS21Compliance(bool $autoLoadMigrations, array $migratorPaths, array $orderedMigrations): void
    {
        if ($autoLoadMigrations) {
            throw new RuntimeException('S21 violation: packman.schema.auto_load_migrations must be false.');
        }
        $paths = $migratorPaths;
        foreach ($orderedMigrations as $step) {
            foreach ($step['paths'] ?? [] as $path) {
                $paths[] = $path;
            }
        }
        foreach ($paths as $path) {
            $normalized = str_replace('\\', '/', $path);
            foreach (self::VENDOR_MIGRATION_PATTERNS as $pattern) {
                if (preg_match($pattern, $normalized) === 1) {
                    throw new RuntimeException("S21 violation: vendor migration path forbidden: {$path}");
                }
            }
        }
    }

    public function assertStagingNameFits(string $stagingDb): void
    {
        if (strlen($stagingDb) > 63) {
            throw new InvalidArgumentException("Staging template database name exceeds 63 bytes: {$stagingDb}");
        }
    }

    /** @param list<array<string, mixed>> $orderedMigrations */
    public function assertOrderedMigrationsPresent(array $orderedMigrations): void
    {
        if ($orderedMigrations === []) {
            throw new InvalidArgumentException('At least one ordered tenant migration is required.');
        }
    }

    public function assertHex32(string $value): void
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $value) !== 1) {
            throw new InvalidArgumentException("Expected 32-hex recovery_generation; got {$value}.");
        }
    }

    public function assertExtensionAllowed(string $extension): void
    {
        if ($extension === 'citext') {
            throw new InvalidArgumentException('citext extension is forbidden (V8).');
        }
    }

    /** @param array<string, mixed> $report */
    public function assertVerificationPassed(array $report): void
    {
        $checks = array_column($report['assertions'] ?? [], 'passed', 'gate');
        if (($report['passed'] ?? false) !== true || count($checks) !== count(self::REQUIRED_GATES)
            || array_diff_key(array_fill_keys(self::REQUIRED_GATES, true), $checks) !== []
            || array_filter($checks, static fn (mixed $value): bool => $value !== true) !== []) {
            throw new RuntimeException('Template catalog verification failed: '.json_encode($report, JSON_THROW_ON_ERROR));
        }
    }
}
