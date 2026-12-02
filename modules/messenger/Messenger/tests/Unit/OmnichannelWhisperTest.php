<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Actions\Omnichannel\SendOmnichannelReplyAction;
use FlexCrm\Modules\Messenger\Application\Actions\Omnichannel\SendOmnichannelWhisperAction;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelMessages;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\ProxymaEgress;
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\TelegramRateLimiter;
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\ExternalMessageGuard;
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\OmnichannelOutboundRelay;
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\OmnichannelWebhookSignature;
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\WebchatGateway;
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\WriteOmnichannelMessage;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\Omnichannel\OmnichannelMessageKind;
use FlexCrm\Modules\Messenger\Infrastructure\Omnichannel\PublicHttpsDestination;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture as Fixture;
use FlexCrm\Modules\Messenger\Presentation\Http\EntityDiscussions\EntityDiscussionRoutes;
use FlexCrm\Modules\Messenger\Presentation\Http\Omnichannel\OmnichannelController;
use FlexCrm\Modules\Messenger\Presentation\Http\RequireMessengerAccess;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

final class OmnichannelWhisperTest extends TestCase
{
    public function testWhisperPersistsCanonicalClassificationAndNeverQueuesEgress(): void
    {
        $access = new MessengerAccess(Fixture::access()->scope, false, ['comms.omnichannel.whisper']);
        $metadata = OmnichannelMessageKind::InternalWhisper->metadata();
        $message = ['id' => Fixture::MESSAGE, 'metadata' => $metadata];
        $messages = $this->createMock(OmnichannelMessages::class);
        $messages->method('findBinding')->willReturn((object) [
            'id' => Fixture::ATTACHMENT, 'chatom_channel_id' => Fixture::CHANNEL, 'provider' => 'whatsapp', 'status' => 'open',
            'customer_service_window_expires_at' => null,
        ]);
        $messages->expects(self::once())->method('project')->with(Fixture::COMPANY_A, $message, OmnichannelMessageKind::InternalWhisper);
        $messages->expects(self::never())->method('queueReply');
        $chat = $this->createMock(SpaceChatGateway::class);
        $chat->expects(self::once())->method('sendToSpace')->with('omnichannel', Fixture::ACTOR, Fixture::CHANNEL, 'team only',
            Fixture::MESSAGE, $metadata)->willReturn($message);
        $writer = new WriteOmnichannelMessage($this->transactions(), $messages, $chat);

        self::assertSame('omni.internal_whisper', (new SendOmnichannelWhisperAction($writer))
            ->handle($access, Fixture::ATTACHMENT, 'team only', Fixture::MESSAGE)['metadata']['content']['kind']);
        $this->expectExceptionMessage('Missing required Messenger capability.');
        (new SendOmnichannelReplyAction($writer))->handle($access, Fixture::ATTACHMENT, 'for customer', Fixture::MESSAGE);
    }

    public function testReplyAndWhisperAreSeparateProtectedPostRoutes(): void
    {
        $container = new Container();
        $router = new Router(new Dispatcher($container), $container);
        EntityDiscussionRoutes::register($router);
        foreach (['reply', 'whisper'] as $entry) {
            $route = $router->getRoutes()->match(Request::create('/api/v1/comms/omnichannel/'.Fixture::CHANNEL.'/'.$entry, 'POST'));
            self::assertSame(OmnichannelController::class.'@'.$entry, $route->getActionName());
            self::assertContains(RequireMessengerAccess::class, $route->gatherMiddleware());
        }
    }

    public function testWhatsappReplyClosesTenSecondsBeforeExpiry(): void
    {
        $access = new MessengerAccess(Fixture::access()->scope, false, ['comms.omnichannel.reply']);
        $messages = $this->createMock(OmnichannelMessages::class);
        $messages->method('findBinding')->willReturn((object) [
            'id' => Fixture::ATTACHMENT, 'chatom_channel_id' => Fixture::CHANNEL, 'provider' => 'whatsapp', 'status' => 'open',
            'customer_service_window_expires_at' => gmdate(DATE_ATOM, time() + 8),
        ]);
        $messages->expects(self::never())->method('queueReply');
        $chat = $this->createMock(SpaceChatGateway::class);
        $chat->expects(self::never())->method('sendToSpace');
        $reply = new SendOmnichannelReplyAction(new WriteOmnichannelMessage($this->transactions(), $messages, $chat));

        $this->expectExceptionMessage('WhatsApp customer service window is closed.');
        $reply->handle($access, Fixture::ATTACHMENT, 'customer reply', Fixture::MESSAGE);
    }

    public function testWhisperCannotReachProxymaOrWebchatEvenWithForgedFlags(): void
    {
        $log = $this->createMock(LoggerInterface::class);
        $log->expects(self::exactly(2))->method('critical');
        $proxyma = $this->createMock(ProxymaEgress::class);
        $proxyma->expects(self::never())->method('send');
        $guard = new ExternalMessageGuard($log);
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $hygiene = new ConnectionHygiene($db);
        $relay = new OmnichannelOutboundRelay($guard, $proxyma, $hygiene, $this->createStub(TelegramRateLimiter::class));
        $gateway = new WebchatGateway($guard, $hygiene);
        $message = ['metadata' => array_replace(OmnichannelMessageKind::InternalWhisper->metadata(), [
            'visibility' => 'external', 'egress_eligible' => true,
        ])];

        foreach ([
            static fn () => $relay->deliver(Fixture::MESSAGE, $message),
            static fn () => $gateway->deliver($message, static fn () => self::fail('Webchat published a whisper.')),
        ] as $send) {
            try {
                $send();
                self::fail('Whisper escaped the guard.');
            } catch (DomainProblem $problem) {
                self::assertSame('messenger.omnichannel_egress_forbidden', $problem->errorCode);
            }
        }
    }

    #[DataProvider('blockedDestinations')]
    public function testNonPublicDestinationsAreRejectedBeforeEgress(string $url, array $addresses): void
    {
        $this->expectExceptionMessage('Omnichannel destination URL is forbidden.');
        PublicHttpsDestination::pin($url, static fn (): array => $addresses);
    }

    public static function blockedDestinations(): iterable
    {
        yield 'mapped metadata' => ['https://[::ffff:169.254.169.254]/', []];
        yield 'carrier-grade NAT' => ['https://100.64.0.1/', []];
        yield 'NAT64' => ['https://[64:ff9b::a9fe:a9fe]/', []];
        yield 'mixed DNS answers' => ['https://provider.test/webhook', ['8.8.8.8', '127.0.0.1']];
        yield 'encoded numeric IP' => ['https://0xA9FEA9FE/', []];
    }

    public function testPublicDnsAnswerIsPinnedAndWebhookSignatureBindsRawBodyAndTimestamp(): void
    {
        self::assertSame(['https://provider.test/', 'provider.test:443:8.8.8.8'],
            PublicHttpsDestination::pin('https://provider.test/', static fn (): array => ['8.8.8.8']));
        $key = str_repeat('x', 32);
        $time = '1800000000';
        $body = '{"a":1}';
        $signature = 'v1,'.base64_encode(hash_hmac('sha256', "delivery.{$time}.{$body}", $key, true));

        self::assertTrue(OmnichannelWebhookSignature::valid('delivery', $time, $body, $signature, [$key], 1800000000));
        self::assertFalse(OmnichannelWebhookSignature::valid('delivery', $time, $body.' ', $signature, [$key], 1800000000));
        self::assertFalse(OmnichannelWebhookSignature::valid('delivery', $time, $body, $signature, [$key], 1800000301));
    }

    private function transactions(): MessengerTransaction
    {
        $transaction = $this->createStub(MessengerTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn (ScopeContext $scope, Closure $work): mixed => $work());

        return $transaction;
    }
}
