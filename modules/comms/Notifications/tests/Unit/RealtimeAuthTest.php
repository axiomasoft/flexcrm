<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Unit;

use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\FlexCrmChannelNamer;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeChannelAccess;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Domain\RealtimePrincipal;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbCredentials;
use FlexCrm\Modules\Notifications\Presentation\Http\RealtimeAuthController;
use FlexCrm\Modules\Notifications\Presentation\Http\RealtimePrincipalResolver;
use Illuminate\Config\Repository;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class RealtimeAuthTest extends TestCase
{
    private const string ACCOUNT = '018f1500-1234-7000-8000-000000000001';
    private const string HEX = '018f1500123470008000000000000001';
    private const string ACTOR = '018f1500-1234-7000-8000-000000000002';

    public function testCanonicalBareNamesAndChannelTaxonomy(): void
    {
        $namer = $this->namer();
        $room = $namer->channel(SpaceId::from('messenger'), self::ACTOR);
        self::assertSame('chatom.tenant.'.self::HEX.'.msg.'.self::ACTOR.'.v2', $room);
        self::assertSame('acc.'.self::HEX.'.user.'.self::ACTOR, $namer->user(ActorRef::of('user', self::ACTOR)));
        self::assertSame(2, $namer->parse('presence-'.$room)['version']);
        self::assertNull($namer->parse('presence-'.str_replace('.msg.', '.omni.', $room)));
        self::assertNull($namer->parse('private-user.'.self::ACTOR));
        self::assertNull($namer->parse('private-'.$room.'0'.str_repeat('0', 18)));
    }

    public function testSignedUserAuthDoesNotMarkSocketSignedIn(): void
    {
        $principal = $this->principal();
        $sessions = $this->createMock(RealtimeSessions::class);
        $sessions->expects(self::never())->method('bind');
        $sessions->method('epoch')->willReturn(3);
        $sessions->expects(self::once())->method('matches')->with('100.200', $principal->userKey, 3)->willReturn(false);
        $access = $this->createMock(RealtimeChannelAccess::class);
        $access->expects(self::never())->method('allows');
        $controller = $this->controller($principal, $sessions, $access);

        $response = $controller->user(Request::create('/broadcasting/user-auth', 'POST', [
            'socket_id' => '100.200', 'user_id' => 'attacker-chosen', 'session_id' => 'attacker-chosen',
        ]));
        self::assertSame(200, $response->getStatusCode());
        $auth = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($principal->userKey, json_decode($auth['user_data'], true, flags: JSON_THROW_ON_ERROR)['id']);
        self::assertSame('test:'.hash_hmac('sha256', '100.200::user::'.$auth['user_data'], 'test-secret'), $auth['auth']);

        $response = $controller->channel(Request::create('/broadcasting/auth', 'POST', [
            'socket_id' => '100.200', 'channel_name' => 'private-acc.'.self::HEX.'.user.'.self::ACTOR,
        ]));
        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('realtime_user_signin_required', $response->getContent());
    }

    public function testForeignTenantAndStaleOrForbiddenChannelsAreDenied(): void
    {
        $sessions = $this->createStub(RealtimeSessions::class);
        $sessions->method('matches')->willReturn(true);
        $access = $this->createMock(RealtimeChannelAccess::class);
        $access->expects(self::once())->method('allows')->willReturn(false);
        $controller = $this->controller($this->principal(), $sessions, $access);
        $root = 'chatom.tenant.'.self::HEX;
        foreach ([
            'private-user.'.self::ACTOR,
            'private-acc.'.str_repeat('a', 32).'.user.'.self::ACTOR,
            'presence-'.$root.'.omni.'.self::ACTOR.'.v2',
            'private-'.$root.'.ent.'.self::ACTOR.'.v1',
        ] as $channel) {
            self::assertSame(403, $controller->channel(Request::create('/api/v1/realtime/auth', 'POST',
                ['socket_id' => '100.200', 'channel_name' => $channel]))->getStatusCode());
        }
    }

    public function testPresenceChannelReturnsSignedChannelDataAndMissingCredentialsFailClosed(): void
    {
        $sessions = $this->createStub(RealtimeSessions::class);
        $sessions->method('epoch')->willReturn(3);
        $sessions->method('matches')->willReturn(true);
        $access = $this->createMock(RealtimeChannelAccess::class);
        $access->expects(self::once())->method('allows')->willReturn(true);
        $controller = $this->controller($this->principal(), $sessions, $access);
        $channel = 'presence-chatom.tenant.'.self::HEX.'.msg.'.self::ACTOR.'.v2';

        $response = $controller->channel(Request::create('/broadcasting/auth', 'POST', [
            'socket_id' => '100.200', 'channel_name' => $channel,
        ]));
        self::assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['user_id' => self::ACTOR], json_decode($body['channel_data'], true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('test:'.hash_hmac('sha256', '100.200:'.$channel.':'.$body['channel_data'], 'test-secret'), $body['auth']);

        $this->expectException(\RuntimeException::class);
        (new ReverbCredentials(new Repository(['broadcasting' => ['connections' => ['reverb' => [
            'key' => 'test', 'secret' => '', 'app_id' => 'test',
            'options' => ['host' => 'localhost', 'port' => 8081, 'scheme' => 'http'],
        ]]]])))->read();
    }

    private function namer(): FlexCrmChannelNamer
    {
        $tenant = $this->createStub(TenantContext::class);
        $tenant->method('current')->willReturn(TenantKey::from(self::ACCOUNT));

        return new FlexCrmChannelNamer($tenant, static fn (): int => 2);
    }

    private function principal(): RealtimePrincipal
    {
        $scope = new ScopeContext('flexcrm', self::ACCOUNT, 'test', self::ACCOUNT, ScopeMode::Scoped, [self::ACCOUNT],
            self::ACTOR, self::ACTOR, SchemaSearchPath::from(['comms', 'pg_temp']), scopeGucNoun: 'company',
            binding: new TenantBindingExpectation('test-resource', 'test', 'test-generation'));

        return new RealtimePrincipal($scope, 'server-session');
    }

    private function controller(RealtimePrincipal $principal, RealtimeSessions $sessions, RealtimeChannelAccess $access): RealtimeAuthController
    {
        $principals = $this->createStub(RealtimePrincipalResolver::class);
        $principals->method('resolve')->willReturn($principal);
        $credentials = new ReverbCredentials(new Repository(['broadcasting' => ['connections' => ['reverb' => [
            'key' => 'test', 'secret' => 'test-secret', 'app_id' => 'test',
            'options' => ['host' => 'localhost', 'port' => 8081, 'scheme' => 'http'],
        ]]]]));

        return new RealtimeAuthController($principals, $sessions, $this->namer(), $access, $credentials);
    }
}
