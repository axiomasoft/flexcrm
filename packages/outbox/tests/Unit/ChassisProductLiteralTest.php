<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Outbox\Database\Migrations\IntegrationPartitionMaintenanceMigration;
use FlexChassis\Outbox\Database\Migrations\IntegrationSchemaInstaller;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Verifies W3 / I-8 product neutrality, zero session advisory locks, zero DEFAULT partitions,
 * and non-transactional maintenance migration posture across packages/outbox.
 */
final class ChassisProductLiteralTest extends TestCase
{
    private const string FORBIDDEN_SRC_PATTERN = '/\b(?:flexcrm|edufy|school_id|construction|smeta|vaulter|packman|tariffler|billium|commerz|azguard|ks2|company_id|cp_runtime|crm_core_runtime|office_files_runtime|comms_social_runtime|ai_gateway_runtime|mark_recorded|archive_pending|archive_completed|archive_failed)\b|402-fz|Illuminate\\\\Database\\\\Eloquent|curl_(?:init|exec)|CURL_LOCK_DATA_COOKIE|pg_(?:try_)?advisory_lock\(|PARTITION\s+OF\s+.*\s+DEFAULT/i';

    private const string FORBIDDEN_DB_PATTERN = '/\b(?:flexcrm|edufy|school_id|construction|vaulter|packman|company_id|cp_runtime|crm_core_runtime|office_files_runtime|comms_social_runtime|ai_gateway_runtime|mark_recorded|archive_pending|archive_completed|archive_failed)\b|Illuminate\\\\Database\\\\Eloquent|pg_(?:try_)?advisory_lock\(|PARTITION\s+OF\s+.*\s+DEFAULT/i';

    public function test_outbox_src_and_database_contain_zero_forbidden_terms(): void
    {
        $srcRoot = dirname(__DIR__, 2).'/src';
        $dbRoot = dirname(__DIR__, 2).'/database';

        $this->assertDirectoryExists($srcRoot);
        $this->assertDirectoryExists($dbRoot);

        $srcFiles = $this->scanPhpFiles($srcRoot, self::FORBIDDEN_SRC_PATTERN);
        $this->assertGreaterThan(0, $srcFiles['scanned']);
        $this->assertSame([], $srcFiles['violations'], 'Forbidden terms in src: '.json_encode($srcFiles['violations']));

        $dbFiles = $this->scanPhpFiles($dbRoot, self::FORBIDDEN_DB_PATTERN);
        $this->assertGreaterThan(0, $dbFiles['scanned']);
        $this->assertSame([], $dbFiles['violations'], 'Forbidden terms in database: '.json_encode($dbFiles['violations']));
    }

    public function test_maintenance_migration_runs_outside_transaction(): void
    {
        require_once dirname(__DIR__, 2).'/database/migrations/integration_schema_installer.php';
        $installer = new IntegrationSchemaInstaller();
        $migration = $installer->createMaintenanceMigration(new DateTimeImmutable('2026-11-20T00:00:00+00:00'));

        $this->assertInstanceOf(IntegrationPartitionMaintenanceMigration::class, $migration);
        $this->assertFalse($migration->withinTransaction);
    }

    /**
     * @return array{scanned: int, violations: list<array{file: string, match: string}>}
     */
    private function scanPhpFiles(string $root, string $pattern): array
    {
        $scanned = 0;
        $violations = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        /** @var SplFileInfo $file */
        foreach ($it as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $scanned++;
            $content = (string) file_get_contents($file->getPathname());
            if (preg_match_all($pattern, $content, $matches) > 0) {
                foreach (array_unique($matches[0]) as $matched) {
                    $violations[] = [
                        'file' => $file->getPathname(),
                        'match' => $matched,
                    ];
                }
            }
        }

        return ['scanned' => $scanned, 'violations' => $violations];
    }
}
