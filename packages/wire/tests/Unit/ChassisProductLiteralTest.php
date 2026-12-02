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
                self::assertDoesNotMatchRegularExpression(
                    '/flexcrm|vaulter|packman|company_id|company_mode|verify_epoch_fence_v1|acc_epoch_fence|\bcomms\b|cns|aifina|edufy|school_id|construction|ini_set\(|pinTimeout|CURL_LOCK_DATA_COOKIE|pg_(?:try_)?advisory_lock\(/i',
                    $php,
                    'Forbidden product or runtime literal found in '.$file->getPathname(),
                );
            }
        }
    }
}
