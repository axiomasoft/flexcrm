<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class ChassisProductLiteralTest extends TestCase
{
    private const string FORBIDDEN_PATTERN = '/\b(?:flexcrm|edufy|school_id|construction|smeta|ks2)\b|402-fz|PDO::PGSQL_|CURL_LOCK_DATA_COOKIE|pg_(?:try_)?advisory_lock\(/i';

    public function testRuntimeSourceIsProductNeutralAndProviderWithinLocLimit(): void
    {
        $srcRoot = dirname(__DIR__, 2).'/src';
        self::assertDirectoryExists($srcRoot);

        $scanned = 0;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot));
        foreach ($iterator as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $scanned++;
            $php = file_get_contents($file->getPathname());
            self::assertIsString($php);
            self::assertDoesNotMatchRegularExpression(self::FORBIDDEN_PATTERN, $php, $file->getPathname());
        }
        self::assertGreaterThan(0, $scanned);

        $providerLines = file($srcRoot.'/RuntimeServiceProvider.php');
        self::assertIsArray($providerLines);
        self::assertLessThanOrEqual(80, count($providerLines));
    }
}
