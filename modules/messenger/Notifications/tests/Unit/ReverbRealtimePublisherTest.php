<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Unit;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\FlexCrmChannelNamer;
use FlexCrm\Modules\Notifications\Domain\RealtimeRejected;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbCredentials;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbRealtimePublisher;
use Illuminate\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReverbRealtimePublisherTest extends TestCase
{
    private const string ACCOUNT = '018f1500-1234-7000-8000-000000000001';
    private const string HEX = '018f1500123470008000000000000001';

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

        return new ReverbRealtimePublisher(
            $http,
            $credentials,
            new FlexCrmChannelNamer($tenant, static fn (): int => 1),
            new ConnectionHygiene($db),
        );
    }
}
