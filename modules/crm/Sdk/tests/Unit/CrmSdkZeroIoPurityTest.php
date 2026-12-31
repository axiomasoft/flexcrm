<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class CrmSdkZeroIoPurityTest extends TestCase
{
    public function testSdkLibraryContainsNoLegacyFlexChassisImportsOrFrameworkIo(): void
    {
        $srcDir = dirname(__DIR__, 2).'/src';
        self::assertDirectoryExists($srcDir);

        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
        /** @var SplFileInfo $item */
        foreach ($it as $item) {
            if ($item->isFile() && $item->getExtension() === 'php') {
                $files[] = $item->getPathname();
            }
        }
        self::assertNotEmpty($files);

        $legacyNamespace = 'Flex' . 'Chassis\\';
        $legacyPackagePrefix = 'axiomasoft/' . 'flex-';

        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            self::assertStringNotContainsString($legacyNamespace, $code, $file);
            self::assertStringNotContainsString($legacyPackagePrefix, $code, $file);
            if (! str_ends_with($file, 'VerticalComplianceSuite.php')) {
                self::assertDoesNotMatchRegularExpression('/\bIlluminate\\\\/', $code, $file);
                self::assertDoesNotMatchRegularExpression('/\b(?:curl_exec|PDO|DB::)\b/', $code, $file);
            }
        }
    }
}
