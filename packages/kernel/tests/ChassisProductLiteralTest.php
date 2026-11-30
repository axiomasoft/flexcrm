<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Enforces W3 / I-8 product and vertical neutrality across all packages/<pkg>/src/** trees.
 */
final class ChassisProductLiteralTest extends TestCase
{
    private const string FORBIDDEN_PATTERN = '/\b(?:flexcrm|edufy|school_id|construction|smeta|vaulter|tariffler|billium|commerz|azguard|ks2)\b|402-fz|Illuminate\\\\Database\\\\Eloquent|curl_(?:init|exec)|CURL_LOCK_DATA_COOKIE/i';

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

    public function test_real_chassis_packages_src_contain_zero_product_or_vertical_literals(): void
    {
        $packagesRoot = dirname(__DIR__, 2);
        $this->assertDirectoryExists($packagesRoot);

        $report = self::scanPackagesRoot($packagesRoot);
        $this->assertGreaterThan(0, $report['scanned_files'], 'Expected at least one PHP source file under packages/*/src.');
        $this->assertSame([], $report['violations'], 'Forbidden product/vertical/vendor terms found in packages/*/src: '.json_encode($report['violations']));
    }

    public function test_scanner_trips_on_injected_product_vertical_and_eloquent_literals(): void
    {
        $samples = [
            'product_lower' => '<?php $x = "'."flex".'crm";',
            'product_camel' => '<?php namespace '."Flex"."Crm".'\\Kernel;',
            'sister_product' => '<?php $y = "'."ed"."ufy".'";',
            'school_col' => '<?php $c = "'."school"."_id".'";',
            'vertical_cns' => '<?php $v = "'."con"."struction".'";',
            'smeta_term' => '<?php $s = "'."sm"."eta".'";',
            'vendor_vaulter' => '<?php $p = "'."vaul"."ter".'";',
            'eloquent_import' => '<?php use '.'Illuminate\\Database\\'.'Eloquent\\Model;',
        ];

        foreach ($samples as $name => $phpCode) {
            $pkgSrc = $this->tempDir.'/pkg_'.$name.'/src';
            mkdir($pkgSrc, 0755, true);
            file_put_contents($pkgSrc.'/Bad.php', $phpCode);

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

        $entries = scandir($packagesRoot);
        if ($entries === false) {
            return ['scanned_files' => 0, 'violations' => []];
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $srcDir = $packagesRoot.'/'.$entry.'/src';
            if (! is_dir($srcDir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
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

        return ['scanned_files' => $scanned, 'violations' => $violations];
    }

    private function deleteDirectory(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path) && ! is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
