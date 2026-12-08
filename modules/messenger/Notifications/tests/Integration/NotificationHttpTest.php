<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Actions\DispatchNotificationBatchHandler;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Application\Services\RealtimeIntentWorker;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Contracts\RealtimeBroker;
use FlexCrm\Modules\Notifications\Domain\RealtimePrincipal;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbCredentials;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgChannelVersions;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgNotificationEvents;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgRealtimeIntents;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

require_once __DIR__.'/NotificationDatabaseTestCase.php';
require_once __DIR__.'/ReverbTestSocket.php';

#[Group('postgres')]
final class NotificationHttpTest extends NotificationDatabaseTestCase
{
    public function testBootstrapAuthorizesAgainstTheLiveVersionAndReturnsTheMissedMessage(): void
    {
        $member = $this->scope(Uuid::uuid7()->toString());
        $channel = $this->channel($member);
        $message = $this->postMessage($member, $channel);
        $this->rotate($member, $channel);
        $body = ['channels' => [$channel => ['acl_version' => 1]]];
        $this->admit($member);
        $this->postJson('/api/v1/comms/sync/bootstrap', $body)->assertOk()
            ->assertJsonPath("channels.{$channel}.status", 'delta')
            ->assertJsonPath("channels.{$channel}.acl_version", 2)
            ->assertJsonPath("channels.{$channel}.messages.0.id", $message)
            ->assertJsonPath("channels.{$channel}.messages.0.body", 'Private message');
        $body['channels'][$channel]['after_message_id'] = Uuid::uuid7()->toString();
        $this->postJson('/api/v1/comms/sync/bootstrap', $body)->assertOk()
            ->assertJsonPath("channels.{$channel}.status", 'gap_repair_required');
        $this->admit($this->scope(Uuid::uuid7()->toString()));
        $this->postJson('/api/v1/comms/sync/bootstrap', $body)->assertOk()
            ->assertJsonPath("channels.{$channel}", ['status' => 'revoked']);
    }

    public function testInboxReadAndPreferencesUseTheAdmittedActorAndUnsignedWireIsRejected(): void
    {
        $scope = $this->scope(Uuid::uuid7()->toString());
        $other = $this->scope(Uuid::uuid7()->toString());
        $this->getJson('/api/v1/notifications')->assertForbidden();
        $this->admit($scope);
        $this->stageNotification($scope, Uuid::uuid7()->toString());
        $this->stageNotification($other, Uuid::uuid7()->toString());
        $inbox = $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1, 'items');
        $otherRow = $this->app->make(Notifications::class)->inbox($other, null, false)['items'][0];
        $this->postJson("/api/v1/notifications/{$otherRow->id}/read")->assertOk()->assertJsonPath('updated', 0);
        $id = $inbox->json('items.0.id');
        $this->postJson("/api/v1/notifications/{$id}/read")->assertOk()->assertJsonPath('updated', 1);
        $this->stageNotification($scope, Uuid::uuid7()->toString());
        $this->postJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('updated', 1);
        $this->getJson('/api/v1/notifications?unread_only=true')->assertOk()->assertJsonCount(0, 'items');
        $this->putJson('/api/v1/notifications/preferences', ['category' => 'approval', 'digest_mode' => 'daily'])->assertOk();
        $this->getJson('/api/v1/notifications/preferences')->assertOk()->assertJsonPath('items.0.digest_mode', 'daily');
        $this->putJson('/api/v1/notifications/preferences', ['category' => 'requires_ack', 'digest_mode' => 'off'])
            ->assertUnprocessable();
        $this->postJson('/internal/v1/comms/dispatch-notification-batch', ['items' => []])->assertUnauthorized();
    }

    #[Group('reverb')]
    public function testLiveSocketRequiresSigninReceivesOnlyRotationAndIsTerminatedByTheWorker(): void
    {
        // Start the test broker with the same Reverb credentials and Redis DB 4 as this process.
        [$key, $secret, , $options] = $this->app->make(ReverbCredentials::class)->read();
        self::assertContains($options['host'], ['127.0.0.1', 'localhost', 'reverb']);
        self::assertSame('http', $options['scheme']);
        $origin = config('reverb.apps.apps.0.allowed_origins.0');
        self::assertIsString($origin);
        $scope = $this->scope(Uuid::uuid7()->toString(), Uuid::uuid7()->toString());
        $system = $this->scope(null, $scope->accountId);
        $principal = $this->admit($scope);
        $channel = $this->channel($scope);
        $names = $this->app->make(RealtimeChannelNames::class);
        $old = 'private-'.$names->versioned($principal->accountHex, 'msg', $channel, 1);
        $socket = new ReverbTestSocket($options['host'], $options['port'], $key, $origin);
        $connected = $socket->receive();
        self::assertSame('pusher:connection_established', $connected['event']);
        $id = json_decode($connected['data'], true, flags: JSON_THROW_ON_ERROR)['socket_id'];

        $auth = ['socket_id' => $id, 'channel_name' => $old];
        $this->postJson('/api/v1/realtime/auth', $auth)->assertForbidden()
            ->assertJsonPath('code', 'realtime_user_signin_required');
        $socket->send('pusher:subscribe', ['channel' => $old, 'auth' => $key.':'.hash_hmac('sha256', $id.':'.$old, $secret)]);
        $denied = $socket->receive();
        self::assertSame('pusher:subscription_error', $denied['event']);
        self::assertSame(403, json_decode($denied['data'], true, flags: JSON_THROW_ON_ERROR)['status']);

        $signin = $this->postJson('/broadcasting/user-auth', ['socket_id' => $id, 'user_id' => 'caller-supplied'])
            ->assertOk()->json();
        self::assertSame($principal->userKey, json_decode($signin['user_data'], true, flags: JSON_THROW_ON_ERROR)['id']);
        $socket->send('pusher:signin', $signin);
        self::assertSame('pusher:signin_success', $socket->receive()['event']);
        $this->subscribe($socket, $id, $old);
        $inbox = 'private-'.$names->accountChannel($principal->accountHex, 'user', $scope->actorId);
        $this->subscribe($socket, $id, $inbox);
        $broker = $this->app->make(RealtimeBroker::class);
        $broker->probe();

        $message = $this->postMessage($scope, $channel);
        $this->rotate($scope, $channel);
        $database = $this->workerDatabase();
        $runtime = new SafeTenantRuntime(new ConnectionHygiene($database), new TenantSqlGuard());
        $worker = new RealtimeIntentWorker(new PgRealtimeIntents($database, $runtime, new PgChannelVersions($database)),
            $this->app->make(RealtimeSessions::class), $names, $broker);
        self::assertTrue($worker->process($system));
        self::assertTrue($worker->process($system));
        $rotation = $socket->receive();
        self::assertSame('comms.channel.rotated', $rotation['event']);
        self::assertSame($old, $rotation['channel']);
        self::assertSame('{}', $rotation['data']);
        self::assertFalse($socket->readableWithin(300), 'The old subscription received message content after rotation.');
        foreach ([
            $old,
            'private-user.'.$scope->actorId,
            'private-'.$names->accountChannel(str_repeat('f', 32), 'user', $scope->actorId),
            'presence-'.$names->versioned($principal->accountHex, 'omni', $channel, 1),
        ] as $deniedChannel) {
            $this->postJson('/api/v1/realtime/auth', ['socket_id' => $id, 'channel_name' => $deniedChannel])->assertForbidden();
        }
        $this->postJson('/api/v1/comms/sync/bootstrap', ['channels' => [$channel => ['acl_version' => 1]]])
            ->assertOk()->assertJsonPath("channels.{$channel}.acl_version", 2)
            ->assertJsonPath("channels.{$channel}.messages.0.id", $message);

        $notification = Uuid::uuid7()->toString();
        $this->app->make(Notifications::class)->savePreference($scope, 'approval', 'daily',
            ['timezone' => 'UTC', 'start_minute' => 0, 'end_minute' => 1439]);
        $this->stageNotification($scope, $notification);
        self::assertTrue($worker->process($system, notifications: true));
        $received = $socket->receive();
        self::assertSame('ntf.created', $received['event']);
        self::assertSame($notification, json_decode($received['data'], true, flags: JSON_THROW_ON_ERROR)['source_event_id']);

        (new PgNotificationEvents($database, $runtime, $this->createStub(\FlexChassis\Kernel\Entitlements\TariffGatePort::class)))->clear($system, Uuid::uuid7()->toString(), $scope->actorId, $scope->scopeId);
        $started = hrtime(true);
        self::assertTrue($worker->process($system));
        self::assertNull($socket->receive());
        self::assertLessThanOrEqual(5_000_000_000, hrtime(true) - $started);
    }

    private function admit(ScopeContext $scope): RealtimePrincipal
    {
        $principal = new RealtimePrincipal($scope, bin2hex(random_bytes(32)));
        $this->app->instance(RealtimePrincipal::class, $principal);
        $this->app->make(Router::class)->pushMiddlewareToGroup('api', AdmitNotificationTestActor::class);

        return $principal;
    }

    private function channel(ScopeContext $scope): string
    {
        $channel = Uuid::uuid7()->toString();
        TenantSqlTransaction::run($this->runtimeConnection(), $scope, fn () => $this->app->make(ChannelRepository::class)
            ->openCompanyDirect($scope->scopeId, $channel, $scope->actorId, Uuid::uuid7()->toString()));

        return $channel;
    }

    private function postMessage(ScopeContext $scope, string $channel): string
    {
        $db = $this->runtimeConnection();
        $message = Uuid::uuid7()->toString();
        TenantSqlTransaction::run($db, $scope, static function () use ($db, $scope, $channel, $message): void {
            $db->table('messenger.chatom_msg_messages')->insert([
                'id' => $message, 'channel_id' => $channel, 'position' => 1, 'position_source' => 'commit',
                'sender_type' => 'user', 'sender_id' => $scope->actorId, 'type' => 'regular', 'status' => 'sent',
                'content' => '{}', 'body' => 'Private message', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $db->table('messenger.msg_search_index')->insert([
                'message_id' => $message, 'company_id' => $scope->scopeId, 'space_key' => 'messenger',
                'chatom_channel_id' => $channel, 'sender_id' => $scope->actorId, 'visibility_scope' => 'company_dm',
                'message_visibility' => 'internal_team', 'body_normalized' => 'Private message', 'message_created_at' => now(),
            ]);
        });

        return $message;
    }

    private function rotate(ScopeContext $scope, string $channel): void
    {
        $db = $this->runtimeConnection();
        self::assertSame(1, TenantSqlTransaction::run($db, $scope, fn () => $db->table('messenger.msg_channel_scopes')
            ->where('chatom_channel_id', $channel)->update(['acl_version' => 2])));
    }

    private function stageNotification(ScopeContext $scope, string $event): void
    {
        self::assertSame(1, TenantSqlTransaction::run($this->runtimeConnection(), $scope,
            fn () => $this->app->make(DispatchNotificationBatchHandler::class)->handle($scope->scopeId, [(object) [
                'source_event_id' => $event, 'recipient_id' => $scope->actorId,
                'category' => 'approval', 'is_mandatory_immediate' => true,
            ]])));
    }

    private function subscribe(ReverbTestSocket $socket, string $id, string $channel): void
    {
        $auth = $this->postJson('/api/v1/realtime/auth', ['socket_id' => $id, 'channel_name' => $channel])
            ->assertOk()->json('auth');
        $socket->send('pusher:subscribe', ['channel' => $channel, 'auth' => $auth]);
        self::assertSame('pusher_internal:subscription_succeeded', $socket->receive()['event']);
    }
}

/** Provides the verified identity attributes at the service boundary for HTTP requests in this suite. */
final readonly class AdmitNotificationTestActor
{
    public function __construct(private RealtimePrincipal $principal) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $request->attributes->set(RealtimePrincipal::class, $this->principal);
        $request->attributes->set(MessengerAccess::class, new MessengerAccess($this->principal->scope, false, ['comms.messenger.enabled']));

        return $next($request);
    }
}
