<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Unified Phase 01 S17 + S09 neutrality and hygiene gate across all
 * packages/{kernel,wire,outbox,runtime,testing}/{src,database} (.php and .sql files).
 */
final class ChassisProductLiteralTest extends TestCase
{
    private const string FORBIDDEN_PATTERN =
        '/(?:flexcrm|edufy|vaulter|packman|tariffler|billium|commerz|azguard|chatom|sockit|knowkit|proxyma|402-fz)'
        .'|\b(?:school_id|company_id|company_mode|construction|smeta|ks2|comms|cns|aifina'
        .'|cp_runtime|cp_worker|crm_core_runtime|crm_core_worker|office_files_runtime|office_files_worker'
        .'|comms_social_runtime|comms_social_worker|ai_gateway_runtime|ai_gateway_worker'
        .'|mark_recorded|archive_pending|archive_completed|archive_failed'
        .'|verify_epoch_fence_v1|acc_epoch_fence)\b'
        .'|Illuminate\\\\Database\\\\Eloquent|PDO::PGSQL_|curl_(?:init|exec)|CURL_LOCK_DATA_COOKIE|pg_(?:try_)?advisory_lock\(/i';

    /** @var list<string> */
    private const array EXPECTED_PACKAGES = ['kernel', 'wire', 'outbox', 'runtime', 'testing'];

    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/chassis-literal-test-'.bin2hex(random_bytes(5));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->deleteDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function test_real_chassis_packages_src_and_database_contain_zero_forbidden_literals(): void
    {
        $packagesRoot = dirname(__DIR__, 2);
        $this->assertDirectoryExists($packagesRoot);

        foreach (self::EXPECTED_PACKAGES as $pkg) {
            $this->assertDirectoryExists($packagesRoot.'/'.$pkg.'/src', "Expected chassis package '{$pkg}/src' to exist.");
        }

        $report = self::scanPackagesRoot($packagesRoot);
        $this->assertGreaterThan(0, $report['scanned_files'], 'Expected PHP/SQL files under packages/*/{src,database}.');
        $this->assertSame(
            [],
            $report['violations'],
            'Forbidden product/vertical/vendor/advisory-lock literals found in packages/*/{src,database}: '.json_encode($report['violations']),
        );
    }

    public function test_scanner_trips_on_injected_product_vendor_eloquent_sql_and_advisory_lock_literals(): void
    {
        $samples = [
            'product_lower' => ['src/Bad.php', '<?php $x = "'."flex".'crm";'],
            'product_camel' => ['src/Bad.php', '<?php namespace '."Flex"."Crm".'\\Kernel;'],
            'sister_product' => ['src/Bad.php', '<?php $y = "'."ed"."ufy".'";'],
            'school_col' => ['src/Bad.php', '<?php $c = "'."school"."_id".'";'],
            'company_col' => ['src/Bad.php', '<?php $c = "'."company"."_id".'";'],
            'vertical_cns' => ['src/Bad.php', '<?php $v = "'."con"."struction".'";'],
            'comms_term' => ['src/Bad.php', '<?php $v = "'."co"."mms".'";'],
            'cns_term' => ['src/Bad.php', '<?php $v = "'."cn"."s".'";'],
            'aifina_term' => ['src/Bad.php', '<?php $v = "'."ai"."fina".'";'],
            'vendor_vaulter_camel' => ['src/Bad.php', '<?php function to'."Vaulter".'HostUuid(): void {}'],
            'vendor_packman' => ['src/Bad.php', '<?php $k = "'."pack"."man".'.schema";'],
            'eloquent_import' => ['src/Bad.php', '<?php use '.'Illuminate\\Database\\'.'Eloquent\\Model;'],
            'session_advisory_lock' => ['database/Bad.sql', 'SELECT pg_catalog.'."pg_advisory"."_lock".'(1);'],
            'try_advisory_lock' => ['src/Bad.php', '<?php $sql = "SELECT '."pg_try_advisory"."_lock".'(1)";'],
        ];

        foreach ($samples as $name => [$relPath, $code]) {
            $fullPath = $this->tempDir.'/pkg_'.$name.'/'.$relPath;
            mkdir(dirname($fullPath), 0755, true);
            file_put_contents($fullPath, $code);

            $report = self::scanPackagesRoot($this->tempDir);
            $this->assertNotEmpty($report['violations'], "Scanner failed to detect forbidden term in fixture '{$name}'.");

            $this->deleteDirectory($this->tempDir.'/pkg_'.$name);
        }
    }

    /**
     * @return array{scanned_files: int, violations: list<array{file: string, match: string}>}
     */
    public static function scanPackagesRoot(string $packagesRoot): array
    {
        $scanned = 0;
        $violations = [];

        $entries = $packagesRoot === dirname(__DIR__, 2)
            ? self::EXPECTED_PACKAGES
            : scandir($packagesRoot);
        if ($entries === false) {
            return ['scanned_files' => 0, 'violations' => []];
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            foreach (['src', 'database'] as $subdir) {
                $targetDir = $packagesRoot.'/'.$entry.'/'.$subdir;
                if (!is_dir($targetDir)) {
                    continue;
                }

                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($targetDir));
                /** @var SplFileInfo $file */
                foreach ($iterator as $file) {
                    if (!$file->isFile() || !in_array(strtolower($file->getExtension()), ['php', 'sql'], true)) {
                        continue;
                    }
                    $scanned++;
                    $content = (string) file_get_contents($file->getPathname());
                    if (preg_match_all(self::FORBIDDEN_PATTERN, $content, $matches) > 0) {
                        foreach (array_unique($matches[0]) as $matched) {
                            $violations[] = [
                                'file' => $file->getPathname(),
                                'match' => $matched,
                            ];
                        }
                    }
                }
            }
        }

        return ['scanned_files' => $scanned, 'violations' => $violations];
    }

    private function deleteDirectory(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
