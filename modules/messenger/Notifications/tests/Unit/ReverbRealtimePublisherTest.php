<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Unit;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\FlexCrmChannelNamer;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\ResilientReverbRealtimePublisher;
use FlexCrm\Modules\Notifications\Contracts\RealtimeBroker;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Domain\RealtimeRejected;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbCredentials;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbRealtimePublisher;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReverbRealtimePublisherTest extends TestCase
{
    private const string ACCOUNT = '018f1500-1234-7000-8000-000000000001';
    private const string HEX = '018f1500123470008000000000000001';

    public function testContainerCanBuildTheBrokerWithTheSharedRedisFactory(): void
    {
        $container = new Container();
        $container->instance(Config::class, new Repository());
        $container->instance(RealtimeChannelNames::class, $this->createStub(RealtimeChannelNames::class));
        $container->instance(ConnectionHygiene::class, new ConnectionHygiene($this->createStub(DatabaseManager::class)));
        $container->instance(RedisFactory::class, $this->createStub(RedisFactory::class));

        self::assertInstanceOf(RealtimeBroker::class, $container->make(ReverbRealtimePublisher::class));
    }

    public function testPublishChunksToOneHundredAndSignsSortedQueryString(): void
    {
        $channels = [];
        for ($i = 1; $i <= 101; ++$i) {
            $channels[] = sprintf('private-acc.%s.user.018f1500-1234-7000-8000-%012d', self::HEX, $i);
        }
        $http = new HttpFactory();
        $recorded = [];
        $http->fake(static function (HttpRequest $request) use (&$recorded) {
            $recorded[] = $request;

            return HttpFactory::response(['ok' => true], 200);
        });

        $publisher = $this->publisher($http);
        $publisher->publish($channels, 'ntf.created', ['source_event_id' => 'evt-1']);

        self::assertCount(2, $recorded);
        self::assertCount(100, json_decode($recorded[0]->body(), true, flags: JSON_THROW_ON_ERROR)['channels']);
        self::assertCount(1, json_decode($recorded[1]->body(), true, flags: JSON_THROW_ON_ERROR)['channels']);
        parse_str((string) parse_url($recorded[0]->url(), PHP_URL_QUERY), $query);
        self::assertSame(md5($recorded[0]->body()), $query['body_md5']);
        $sig = $query['auth_signature'];
        unset($query['auth_signature']);
        ksort($query);
        $expected = hash_hmac('sha256', "POST\n/apps/comms/events\n".implode('&', array_map(
            static fn (string $k, string $v): string => "{$k}={$v}",
            array_keys($query),
            $query,
        )), 'reverb-secret');
        self::assertSame($expected, $sig);
    }

    public function testCircuitBreakerTripsOnFiveTransientFailuresAndFourXxRejectsWithoutTripping(): void
    {
        $http = new HttpFactory();
        $http->fakeSequence()
            ->push(['error' => 'upstream'], 503)
            ->push(['error' => 'upstream'], 502)
            ->push(['error' => 'upstream'], 429)
            ->push(['error' => 'upstream'], 500)
            ->push(['error' => 'upstream'], 503);

        $publisher = $this->publisher($http);
        $key = self::HEX.':018f1500-1234-7000-8000-000000000002:sess-1';
        for ($i = 0; $i < 5; ++$i) {
            try {
                $publisher->terminate($key);
                self::fail('Expected transient RuntimeException.');
            } catch (RuntimeException $e) {
                self::assertSame('Reverb is temporarily unavailable.', $e->getMessage());
            }
        }

        try {
            $publisher->terminate($key);
            self::fail('Expected open circuit.');
        } catch (RuntimeException $e) {
            self::assertSame('Reverb circuit is open.', $e->getMessage());
        }

        $clientErrHttp = new HttpFactory();
        $clientErrHttp->fake(static fn () => HttpFactory::response(['error' => 'bad'], 400));
        $this->expectException(RealtimeRejected::class);
        $this->publisher($clientErrHttp)->terminate($key);
    }

    public function testInvalidDestinationAndDirtyTransactionAreRejectedBeforeIo(): void
    {
        $http = new HttpFactory();
        $http->preventStrayRequests();
        $publisher = $this->publisher($http);

        try {
            $publisher->terminate('../bad');
            self::fail('Expected InvalidArgumentException on bad user key.');
        } catch (InvalidArgumentException) {
        }

        $conn = $this->createMock(ConnectionInterface::class);
        $conn->method('transactionLevel')->willReturn(1);
        $db = $this->createMock(DatabaseManager::class);
        $db->method('getConnections')->willReturn([$conn]);
        $dirtyPublisher = $this->publisher($http, $db);

        $this->expectException(RuntimePoisonedException::class);
        $dirtyPublisher->terminate(self::HEX.':018f1500-1234-7000-8000-000000000002:sess-1');
    }

    private function publisher(HttpFactory $http, ?DatabaseManager $db = null): ReverbRealtimePublisher
    {
        if ($db === null) {
            $db = $this->createStub(DatabaseManager::class);
            $db->method('getConnections')->willReturn([]);
        }
        $tenant = $this->createStub(TenantContext::class);
        $tenant->method('current')->willReturn(TenantKey::from(self::ACCOUNT));
        $credentials = new ReverbCredentials(new Repository(['broadcasting' => ['connections' => ['reverb' => [
            'key' => 'reverb-key', 'secret' => 'reverb-secret', 'app_id' => 'comms',
            'options' => ['host' => 'reverb', 'port' => 8081, 'scheme' => 'http'],
        ]]]]));
        $redisState = new \ArrayObject();
        $redis = new class($redisState) extends RedisConnection {
            public function __construct(private \ArrayObject $hashes) {}

            public function createSubscription($channels, \Closure $callback, $method = 'subscribe') {}

            public function eval($script, $numberOfKeys = 0, ...$arguments)
            {
                $key = (string) ($arguments[0] ?? '');
                $args = array_slice($arguments, (int) $numberOfKeys);
                if ($script === ResilientReverbRealtimePublisher::CHECK_LUA) {
                    $row = $this->hashes[$key] ?? [];
                    $nowMs = (int) ($args[0] ?? 0);
                    $probeLeaseMs = (int) ($args[1] ?? 3000);
                    $token = (string) ($args[2] ?? '');
                    $state = $row['state'] ?? 'closed';
                    if ($state === 'open') {
                        if ((int) ($row['open_until_ms'] ?? 0) > $nowMs) {
                            return ['reject', (string) ($row['open_until_ms'] ?? '0')];
                        }
                        $row['state'] = 'half_open';
                        $row['probe_token'] = $token;
                        $row['probe_until_ms'] = (string) ($nowMs + $probeLeaseMs);
                        $this->hashes[$key] = $row;

                        return ['allow_probe', $token];
                    }
                    if ($state === 'half_open') {
                        if (($row['probe_token'] ?? '') !== '' && (int) ($row['probe_until_ms'] ?? 0) > $nowMs) {
                            return ['reject', (string) ($row['probe_until_ms'] ?? '0')];
                        }
                        $row['probe_token'] = $token;
                        $row['probe_until_ms'] = (string) ($nowMs + $probeLeaseMs);
                        $this->hashes[$key] = $row;

                        return ['allow_probe', $token];
                    }

                    return ['allow', ''];
                }
                if ($script === ResilientReverbRealtimePublisher::FAILURE_LUA) {
                    $row = $this->hashes[$key] ?? [];
                    $nowMs = (int) ($args[0] ?? 0);
                    $threshold = (int) ($args[1] ?? 5);
                    $openWindowMs = (int) ($args[2] ?? 15000);
                    $failures = (int) ($row['failures'] ?? 0) + 1;
                    $row['failures'] = $failures;
                    if ($failures >= $threshold || ($row['state'] ?? '') === 'half_open') {
                        $row['state'] = 'open';
                        $row['open_until_ms'] = (string) ($nowMs + $openWindowMs);
                        unset($row['probe_token'], $row['probe_until_ms']);
                        $this->hashes[$key] = $row;

                        return 'open';
                    }
                    $row['state'] = 'closed';
                    $this->hashes[$key] = $row;

                    return 'closed';
                }
                if ($script === ResilientReverbRealtimePublisher::SUCCESS_LUA) {
                    unset($this->hashes[$key]);

                    return 'closed';
                }

                return 1;
            }
        };

        return new ReverbRealtimePublisher(
            $http,
            $credentials,
            new FlexCrmChannelNamer($tenant, static fn (): int => 1),
            new ConnectionHygiene($db),
            $redis,
            static fn (): int => 1_000_000,
        );
    }
}
