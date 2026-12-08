<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use FilesystemIterator;
use FlexCrm\Tools\Gate\OrphanedTestFileCheck;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class OrphanedTestFileCheckTest extends TestCase
{
    private string $tempDir;
    private OrphanedTestFileCheck $check;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/flexcrm-orphan-check-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->tempDir, 0700, true));
        $this->check = new OrphanedTestFileCheck();
    }

    protected function tearDown(): void
    {
        if (! is_dir($this->tempDir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($this->tempDir);
    }

    private function writeFile(string $relPath, string $content): void
    {
        $full = $this->tempDir.'/'.$relPath;
        $dir = dirname($full);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($full, $content);
    }

    private function writeStandardFixture(): void
    {
        $this->writeFile('phpunit.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <phpunit>
                <testsuites>
                    <testsuite name="unit-packages">
                        <directory>packages/kernel/tests/Unit</directory>
                    </testsuite>
                    <testsuite name="unit-tools">
                        <directory>tools/tests/Unit</directory>
                    </testsuite>
                </testsuites>
            </phpunit>
            XML);
        $this->writeFile('packages/kernel/tests/Unit/SampleKernelTest.php', "<?php\nfinal class SampleKernelTest {}\n");
        $this->writeFile('tools/tests/Unit/SampleToolsTest.php', "<?php\nfinal class SampleToolsTest {}\n");
        // Vendor tests must be ignored
        $this->writeFile('tools/vendor/foo/BarTest.php', "<?php\nfinal class BarTest {}\n");
    }

    public function test_positive_passes_when_100_percent_of_test_files_are_covered_and_no_local_app_xml_exists(): void
    {
        $this->writeStandardFixture();

        $result = $this->check->check($this->tempDir);

        self::assertTrue($result['ok']);
        self::assertSame(2, $result['discovered_count']);
        self::assertSame(2, $result['covered_count']);
        self::assertSame([], $result['orphaned_files']);
        self::assertSame([], $result['duplicate_files']);
        self::assertSame([], $result['local_app_phpunit_configs']);
        self::assertSame([
            'unit-packages' => ['packages/kernel/tests/Unit/SampleKernelTest.php'],
            'unit-tools' => ['tools/tests/Unit/SampleToolsTest.php'],
        ], $this->check->filesBySuite($this->tempDir));
    }

    public function test_negative_fails_and_reports_exact_path_for_uncovered_orphan_test_file(): void
    {
        $this->writeStandardFixture();
        $this->writeFile('modules/crm/Sales/tests/Unit/FooOrphanTest.php', "<?php\nfinal class FooOrphanTest {}\n");

        $result = $this->check->check($this->tempDir);

        self::assertFalse($result['ok']);
        self::assertSame(3, $result['discovered_count']);
        self::assertSame(2, $result['covered_count']);
        self::assertSame(['modules/crm/Sales/tests/Unit/FooOrphanTest.php'], $result['orphaned_files']);
    }

    public function test_negative_fails_and_reports_exact_path_for_forbidden_local_app_phpunit_xml(): void
    {
        $this->writeStandardFixture();
        $this->writeFile('apps/crm/phpunit.xml', '<phpunit/>');

        $result = $this->check->check($this->tempDir);

        self::assertFalse($result['ok']);
        self::assertSame([], $result['orphaned_files']);
        self::assertSame(['apps/crm/phpunit.xml'], $result['local_app_phpunit_configs']);
    }

    public function test_real_repository_root_phpunit_xml_covers_100_percent_of_discovered_test_files(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $result = $this->check->check($repoRoot);

        self::assertGreaterThanOrEqual(354, $result['discovered_count']);
        self::assertSame(
            [],
            $result['orphaned_files'],
            'Uncovered *Test.php files detected in root phpunit.xml: '.implode(', ', $result['orphaned_files']),
        );
        self::assertSame(
            [],
            $result['duplicate_files'],
            'Duplicate suite assignments detected in root phpunit.xml: '.implode(', ', $result['duplicate_files']),
        );
        self::assertSame($result['discovered_count'], $result['covered_count']);
    }
}
