<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Integration;

use Chatom\Spaces\Contracts\TenantContext;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\FlexCrmChannelNamer;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationsServiceProvider;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\SignedInConnections;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\TenantPusherEvents;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application as LaravelApplication;
use Laravel\Reverb\Application;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Contracts\WebSocketConnection;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelManager;
use Laravel\Reverb\Protocols\Pusher\MetricsHandler;
use Laravel\Reverb\ServerProviderManager;
use Laravel\Reverb\Servers\Reverb\Contracts\PubSubIncomingMessageHandler;
use Laravel\Reverb\Servers\Reverb\Publishing\RedisClientFactory;
use Laravel\Reverb\Servers\Reverb\Publishing\RedisPubSubProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

#[Group('reverb')]
final class ReverbProtocolTest extends TestCase
{
    private Container $previousContainer;
    private LoopInterface $previousLoop;
    private LaravelApplication $app;

    protected function setUp(): void
    {
        $this->previousContainer = Container::getInstance();
        $this->previousLoop = Loop::get();
        // Keep the signed socket's one-hour disconnect timer on the test's own loop.
        Loop::set(new StreamSelectLoop());
        $this->app = new LaravelApplication();
        $this->app->register(NotificationsServiceProvider::class);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        Loop::set($this->previousLoop);
    }

    public function testScalingMetricsResolveAfterBothSubscriberReplies(): void
    {
        $config = new Repository();
        $config->set('reverb.servers.reverb.scaling.enabled', true);
        $this->app->instance('config', $config);
        $handler = $this->app->make(PubSubIncomingMessageHandler::class);
        $redis = $this->getMockBuilder(RedisPubSubProvider::class)
            ->setConstructorArgs([new RedisClientFactory(), $handler, 'test-reverb'])
            ->onlyMethods(['publish'])->getMock();
        $sent = [];
        $redis->expects(self::exactly(2))->method('publish')->willReturnCallback(static function (array $event) use (&$sent): PromiseInterface {
            $sent[] = $event;

            return resolve(2);
        });
        $metrics = new MetricsHandler(new ServerProviderManager($this->app), new ArrayChannelManager(), $redis);
        $this->app->instance(MetricsHandler::class, $metrics);
        $application = new Application('messenger', 'test-key', 'test-secret', 30, 60, ['localhost'], 10000);
        $channels = null;
        $metrics->gather($application, 'channels')->then(static function (array $result) use (&$channels): void {
            $channels = $result;
        });

        $observedRequest = null;
        $handler->listen('metrics', static function (array $event) use (&$observedRequest): void {
            $observedRequest = $event;
        });
        $handler->handle(json_encode($sent[0], JSON_THROW_ON_ERROR));
        self::assertSame($sent[0], $observedRequest);
        $handler->handle(json_encode($sent[1], JSON_THROW_ON_ERROR)); // Local node has no channels.
        self::assertNull($channels);
        $peerReply = ['type' => $sent[1]['type'], 'payload' => ['remote-channel' => ['subscription_count' => 1]]];
        $handler->handle(json_encode($peerReply, JSON_THROW_ON_ERROR));
        self::assertSame($peerReply['payload'], $channels);
        $handler->handle(json_encode($peerReply, JSON_THROW_ON_ERROR)); // The completed request has stopped listening.
    }

    public function testUnsignedSocketCannotSubscribeAndSignedSocketCanBeTerminatedBeforeSubscribing(): void
    {
        $actor = '018f1500-1234-7000-8000-000000000002';
        $account = '018f1500123470008000000000000001';
        $user = $account.':'.$actor.':server-session';
        $socketId = '123.456';
        $sessionEpoch = 5;
        $secret = 'reverb-test-secret';
        $key = 'reverb-test-key';
        $application = new Application('comms', $key, $secret, 30, 60, ['localhost'], 10000);

        $sessions = $this->createMock(RealtimeSessions::class);
        $sessions->expects(self::once())->method('bind')->with($socketId, $user, $sessionEpoch)->willReturn(true);
        $sessions->expects(self::once())->method('forget')->with($socketId);
        $manager = new SignedInConnections($sessions);
        $namer = new FlexCrmChannelNamer($this->createStub(TenantContext::class), static fn (): int => 1);
        $handler = new TenantPusherEvents($manager, $sessions, $namer);

        $socket = new class($this->createStub(WebSocketConnection::class), $application, 'app.flex1.ru', $socketId) extends Connection
        {
            /** @var list<array<string, mixed>> */
            public array $frames = [];
            public int $terminated = 0;

            public function __construct(
                WebSocketConnection $connection,
                Application $application,
                ?string $origin,
                private readonly string $socketId,
            ) {
                parent::__construct($connection, $application, $origin);
            }

            public function identifier(): string
            {
                return 'node-local-socket';
            }

            public function id(): string
            {
                return $this->socketId;
            }

            public function send(string $message): void
            {
                $this->frames[] = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
            }

            public function control(string $type = ''): void {}

            public function terminate(): void
            {
                ++$this->terminated;
            }
        };

        $handler->subscribe($socket, 'private-acc.'.$account.'.user.'.$actor, 'irrelevant');
        self::assertCount(1, $socket->frames);
        self::assertSame(403, json_decode($socket->frames[0]['data'], true, flags: JSON_THROW_ON_ERROR)['status']);
        $claims = json_encode(['id' => $user, 'session_epoch' => $sessionEpoch, 'expires_at' => time() + 15], JSON_THROW_ON_ERROR);
        $handler->handle($socket, 'pusher:signin', [
            'user_data' => $claims, 'auth' => $key.':'.hash_hmac('sha256', $socketId.'::user::'.$claims, $secret),
        ]);
        self::assertCount(2, $socket->frames);
        self::assertSame('pusher:signin_success', $socket->frames[1]['event']);

        $this->app->instance(SignedInConnections::class, $manager);
        $this->app->make(PubSubIncomingMessageHandler::class)->handle(json_encode([
            'type' => 'terminate', 'application' => serialize($application), 'payload' => ['user_id' => $user],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(1, $socket->terminated);
        $manager->unsubscribeFromAll($socket);
    }
}
