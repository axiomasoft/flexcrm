<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Integration;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Notifications\Domain\RealtimeUserKey;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\RedisRealtimeSessions;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Redis\RedisManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

#[Group('redis')]
final class RedisRealtimeSessionsTest extends TestCase
{
    public function testRevocationFencesSigninsAndClearsOnlyTheActorsUnreadBadges(): void
    {
        $socketPath = getenv('FLEXCRM_TEST_REDIS_SOCKET');
        $host = $socketPath ?: (getenv('REDIS_HOST') ?: '127.0.0.1');
        if ($socketPath) {
            self::assertFileExists($socketPath);
            self::assertSame('socket', filetype($socketPath));
        } else {
            self::assertContains($host, ['127.0.0.1', 'localhost', 'redis']);
        }
        $server = ['host' => $host, 'port' => $socketPath ? 0 : (int) (getenv('REDIS_PORT') ?: 6379),
            'password' => getenv('REDIS_PASSWORD') ?: null, 'timeout' => 1.0, 'read_timeout' => 1.0];
        $container = new Container();
        $redis = new RedisManager($container, 'phpredis', [
            'options' => ['prefix' => 'comms_test_'],
            'cache' => $server + ['database' => (int) (getenv('REDIS_CACHE_DB') ?: 0)],
            'reverb_state' => $server + ['database' => 4],
        ]);
        $database = new DatabaseManager($container, new ConnectionFactory($container));
        $sessions = new RedisRealtimeSessions($redis, new ConnectionHygiene($database));
        $cache = $redis->connection('cache');
        $state = $redis->connection('reverb_state');
        $account = Uuid::uuid7()->toString();
        $accountHex = str_replace('-', '', $account);
        $actor = Uuid::uuid7()->toString();
        $event = Uuid::uuid7()->toString();
        $first = RealtimeUserKey::make($account, $actor, str_repeat('a', 64));
        $second = RealtimeUserKey::make($account, $actor, str_repeat('b', 64));
        $socket = random_int(10000000, 99999999).'.'.random_int(10000000, 99999999);
        $newSocket = $socket.'1';
        $epochKey = 'acl:u_ep:'.$actor;
        $otherBadge = 'unread:badge:'.Uuid::uuid7()->toString().':preserved';
        $badges = [];

        try {
            for ($i = 0; $i < 501; ++$i) {
                $badge = 'unread:badge:'.$actor.':'.$i;
                $cache->setex($badge, 60, '1');
                $badges[] = $badge;
            }
            $cache->setex($otherBadge, 60, '2');
            self::assertSame(0, $sessions->epoch($first));
            self::assertTrue($sessions->bind($socket, $first, 0));
            self::assertFalse($sessions->bind($socket, $second, 0));
            self::assertTrue($sessions->bind($newSocket, $second, 0));
            self::assertTrue($sessions->matches($socket, $first, 0));
            self::assertFalse($sessions->matches($socket, $second, 0));
            self::assertEqualsCanonicalizing([$first, $second], $sessions->revoke($account, $actor, $event));
            self::assertEqualsCanonicalizing([$first, $second], $sessions->revoke($account, $actor, $event));
            self::assertSame(1, $sessions->epoch($first));
            self::assertSame('1', (string) $cache->get($epochKey));
            self::assertSame(0, $cache->exists(...$badges));
            self::assertSame('2', (string) $cache->get($otherBadge));
            self::assertFalse($sessions->matches($socket, $first, 0));
            $sessions->forget($socket);
            self::assertFalse($sessions->bind($socket, $first, 0));
            self::assertTrue($sessions->bind($socket, $first, 1));
            $sessions->forget($socket);
            self::assertFalse($sessions->matches($socket, $first, 1));
        } finally {
            $cache->del($otherBadge, $epochKey, "comms:revoked:{$accountHex}:{$event}:{$actor}", ...$badges);
            $state->del("reverb:epoch:{$accountHex}:{$actor}", "reverb:actor:{$accountHex}:{$actor}",
                "reverb:cleared:{$accountHex}:{$event}:{$actor}", 'reverb:signed-in:'.$socket, 'reverb:signed-in:'.$newSocket);
        }
    }
}
