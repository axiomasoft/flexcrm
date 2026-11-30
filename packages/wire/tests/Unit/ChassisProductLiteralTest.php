<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class ChassisProductLiteralTest extends TestCase
{
    public function testSourceIsProductNeutralAndUsesOnlyTransactionAdvisoryLocks(): void
    {
        $source = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../src'));
        foreach ($source as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            if ($file->getExtension() === 'php') {
                $php = file_get_contents($file->getPathname());
                self::assertIsString($php);
                self::assertDoesNotMatchRegularExpression('/flexcrm|edufy|school_id|construction|CURL_LOCK_DATA_COOKIE|pg_(?:try_)?advisory_lock\(/i', $php);
            }
        }
    }
}
