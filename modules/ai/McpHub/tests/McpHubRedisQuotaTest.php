<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Tests;

use FlexCrm\Modules\McpHub\Contracts\McpIdentity;
use FlexCrm\Modules\McpHub\Contracts\McpPrincipal;
use FlexCrm\Modules\McpHub\Infrastructure\Repositories\RedisMcpQuotaRepository;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PhpRedisConnection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class McpHubRedisQuotaTest extends TestCase
{
    public function testAdmissionChecksAccountAndDelegationWindowsInOneRedisCall(): void
    {
        $identity = new McpIdentity('account', 'one', 'company', 'scoped', 'actor', 'role', 'sales', 1, 1, 1, 1);
        $connection = $this->createMock(PhpRedisConnection::class);
        $executions = [];
        $connection->expects(self::exactly(3))->method('eval')->willReturnCallback(
            static function (string $script, int $keyCount, mixed ...$arguments) use (&$executions): int {
                $executions[] = [array_slice($arguments, 0, $keyCount), array_slice($arguments, $keyCount + 1)];
                self::assertStringContainsString("redis.call('TIME')", $script);
                self::assertStringContainsString("redis.call('ZREMRANGEBYSCORE'", $script);
                self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $arguments[$keyCount]);

                return count($executions) === 3 ? 17 : 0;
            },
        );
        $factory = $this->createMock(Factory::class);
        $factory->expects(self::exactly(3))->method('connection')->with('default')->willReturn($connection);
        $repository = new RedisMcpQuotaRepository($factory, 'default');
        self::assertNull($repository->admit(new McpPrincipal($identity, 'user', null, [], [], [], []), false));
        self::assertNull($repository->admit(new McpPrincipal($identity, 'agent', 'run-one', [], [], [], []), true));
        self::assertSame(17, $repository->admit(new McpPrincipal($identity, 'agent', 'run-two', [], [], [], []), true));

        [$listKeys, $listWindows] = $executions[0];
        [$callKeys, $callWindows] = $executions[1];
        self::assertCount(2, $listKeys);
        self::assertCount(4, $callKeys);
        self::assertSame([3_600_000_000, 1_000, 3_600_000_000, 1_000], $listWindows);
        self::assertSame([...$listWindows, 86_400_000_000, 5_000, 86_400_000_000, 5_000], $callWindows);
        self::assertSame($listKeys[0], $callKeys[0]);
        self::assertNotSame($listKeys[1], $callKeys[1]);
        self::assertSame($callKeys[2], $executions[2][0][2]);
        self::assertNotSame($callKeys[3], $executions[2][0][3]);
    }

    public function testInvalidRedisReplyFailsClosed(): void
    {
        $connection = $this->createMock(PhpRedisConnection::class);
        $connection->method('eval')->willReturn(false);
        $factory = $this->createMock(Factory::class);
        $factory->method('connection')->willReturn($connection);
        $repository = new RedisMcpQuotaRepository($factory, 'default');
        $identity = new McpIdentity('account', 'one', 'company', 'scoped', 'actor', 'role', 'sales', 1, 1, 1, 1);

        $this->expectException(RuntimeException::class);
        $repository->admit(new McpPrincipal($identity, 'user', null, [], [], [], []), false);
    }
}
