<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Integration;

use Chatom\Spaces\Contracts\TenantContext;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\FlexCrmChannelNamer;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\SignedInConnections;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\TenantPusherEvents;
use Illuminate\Container\Container;
use Laravel\Reverb\Application;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Contracts\WebSocketConnection;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\PusherPubSubIncomingMessageHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('reverb')]
final class ReverbProtocolTest extends TestCase
{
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

        $original = Container::getInstance();
        $container = new Container();
        $container->instance(ChannelManager::class, $manager);
        Container::setInstance($container);
        try {
            (new PusherPubSubIncomingMessageHandler())->handle(json_encode([
                'type' => 'terminate', 'application' => serialize($application), 'payload' => ['user_id' => $user],
            ], JSON_THROW_ON_ERROR));
        } finally {
            Container::setInstance($original);
        }
        self::assertSame(1, $socket->terminated);
        $manager->unsubscribeFromAll($socket);
    }
}
