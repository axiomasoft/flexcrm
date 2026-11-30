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
        $heartbeat = new ProgressHeartbeat($directory);
        self::assertFalse($heartbeat->isFresh('worker'));
        try {
            $heartbeat->mark('worker');
            self::assertTrue($heartbeat->isFresh('worker'));
            touch($directory.'/worker', time() - 121);
            self::assertFalse($heartbeat->isFresh('worker'));
            $this->expectException(InvalidArgumentException::class);
            $heartbeat->mark('../outside');
        } finally {
            unlink($directory.'/worker');
            rmdir($directory);
        }
    }
}
