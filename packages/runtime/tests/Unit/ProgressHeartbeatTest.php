<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\ProgressHeartbeat;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ProgressHeartbeatTest extends TestCase
{
    public function testMissingStaleAndFreshProgress(): void
    {
        $directory = sys_get_temp_dir().'/progress-test-'.bin2hex(random_bytes(8));
        $nowNs = 10_000_000_000;
        $bootId = 'boot-alpha';
        $heartbeat = new ProgressHeartbeat(
            $directory,
            static function () use (&$nowNs): int {
                return $nowNs;
            },
            static function () use (&$bootId): string {
                return $bootId;
            },
        );

        self::assertFalse($heartbeat->isFresh('worker'));
        try {
            $heartbeat->mark('worker');
            self::assertTrue($heartbeat->isFresh('worker'));

            $nowNs += 121 * 1_000_000_000;
            self::assertFalse($heartbeat->isFresh('worker'));

            $this->expectException(InvalidArgumentException::class);
            $heartbeat->mark('../outside');
        } finally {
            if (is_file($directory.'/worker')) {
                unlink($directory.'/worker');
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }
}
