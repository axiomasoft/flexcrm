<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Integration;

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
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

require_once __DIR__.'/NotificationDatabaseTestCase.php';
require_once __DIR__.'/ReverbTestSocket.php';

#[Group('postgres')]
final class NotificationHttpTest extends NotificationDatabaseTestCase
{
    private ?MessengerAccess $access = null;
    private ?RealtimePrincipal $principal = null;

    public function testBootstrapAuthorizesAgainstTheLiveVersionAndReturnsTheMissedMessage(): void
    {
        $member = $this->actorScope();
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
        $this->admit($this->actorScope());
        $this->postJson('/api/v1/comms/sync/bootstrap', $body)->assertOk()
            ->assertJsonPath("channels.{$channel}", ['status' => 'revoked']);
    }

    public function testInboxReadAndPreferencesUseTheAdmittedActorAndUnsignedWireIsRejected(): void
    {
        $scope = $this->actorScope();
        $other = $this->actorScope();
        $this->getJson('/api/v1/notifications')->assertForbidden();
        $this->admit($scope, ['notifications.inbox.view', 'notifications.inbox.manage', 'notifications.preferences.manage']);
        $this->stageNotification($scope, Uuid::uuid7()->toString());
        $this->stageNotification($other, Uuid::uuid7()->toString());
        $inbox = $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1, 'items');
        $otherRow = $this->app->make(Notifications::class)->inbox($other, null, false)['items'][0];
        $this->postJson("/api/v1/notifications/{$otherRow->id}/read")->assertNotFound()
            ->assertJsonPath('code', 'notification_not_found');
        self::assertSame($otherRow->id, $this->app->make(Notifications::class)->inbox($other, null, true)['items'][0]->id);
        $id = $inbox->json('items.0.id');
        $this->postJson("/api/v1/notifications/{$id}/read")->assertOk()->assertJsonPath('updated', 1);
        $this->postJson("/api/v1/notifications/{$id}/read")->assertOk()->assertJsonPath('updated', 0);
        $this->stageNotification($scope, Uuid::uuid7()->toString());
        $this->postJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('updated', 1);
        $this->getJson('/api/v1/notifications?unread_only=true')->assertOk()->assertJsonCount(0, 'items');
        $before = $this->getJson('/api/v1/notifications/preferences')->assertOk();
        $entity = Uuid::uuid7()->toString();
        $muteKey = 'sub_'.substr(hash('sha256', 'task:'.$entity), 0, 32);
        $this->app->make(Notifications::class)->savePreference($scope, $muteKey, 'off', [
            'state' => 'subscribed_muted', 'entity_type' => 'task', 'entity_id' => $entity,
        ]);
        $after = $this->getJson('/api/v1/notifications/preferences')->assertOk();
        self::assertSame($before->headers->get('ETag'), $after->headers->get('ETag'));
        self::assertStringNotContainsString($entity, $after->getContent());
        self::assertStringNotContainsString($muteKey, $after->getContent());
        $this->putJson('/api/v1/notifications/preferences', ['category' => $muteKey, 'digest_mode' => 'instant'])->assertUnprocessable();
        $this->putJson('/api/v1/notifications/preferences', ['category' => 'approval', 'digest_mode' => 'daily'])->assertOk();
        $this->getJson('/api/v1/notifications/preferences')->assertOk()->assertJsonPath('items.0.digest_mode', 'daily');
        $this->putJson('/api/v1/notifications/preferences', ['category' => 'requires_ack', 'digest_mode' => 'off'])
            ->assertUnprocessable();

        // Wire signs even the rejection. Only the responding cell gets a disposable key.
        $keys = sys_get_temp_dir().'/notification-wire-'.bin2hex(random_bytes(8));
        mkdir($keys, 0700);
        try {
            file_put_contents($keys.'/messenger.json', json_encode([
                'active' => 'current', 'keys' => ['current' => base64_encode(random_bytes(32))],
            ], JSON_THROW_ON_ERROR));
            $this->app['config']->set('messenger.wire_key_directory', $keys);
            $this->postJson('/internal/v1/notifications/dispatch-batch', ['items' => []])->assertUnauthorized();
        } finally {
            unlink($keys.'/messenger.json');
            rmdir($keys);
        }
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
        $scope = $this->actorScope();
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
        $worker = new RealtimeIntentWorker(new PgRealtimeIntents($database, $runtime, new PgChannelVersions($database),
            scopes: new \FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope(),
            authority: $this->app->make(\FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority::class),
            policy: $this->app->make(\FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy::class)),
            $this->app->make(RealtimeSessions::class), $names, $broker);
        // The real worker claims account-wide. Other synthetic channels can precede this pair.
        $connection = $database->connection('pgsql');
        $states = fn () => TenantSqlTransaction::readOnly($connection, $system, fn () => $connection
            ->table('messenger.msg_realtime_publish_intents')->where('account_id', $scope->accountId)
            ->where('chatom_channel_id', $channel)->pluck('status', 'event_name')->all());
        $current = $states();
        self::assertCount(2, $current);
        for ($i = 0; $i < 8 && in_array('pending', $current, true); ++$i) {
            self::assertTrue($worker->process($system));
            $current = $states();
        }
        self::assertSame('expired_stale', $current['comms.message.posted']);
        self::assertSame('published', $current['comms.channel.rotated']);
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
        $this->stageNotification($scope, $notification, publishRealtime: true);
        self::assertTrue($worker->process($system, notifications: true));
        // The socket's legacy admitted fixture has no current recipient inbox proof.
        self::assertFalse($socket->readableWithin(300));

        (new PgNotificationEvents($database, $runtime, $this->createStub(\FlexChassis\Kernel\Entitlements\TariffGatePort::class)))->clear($system, Uuid::uuid7()->toString(), $scope->actorId, $scope->scopeId);
        $started = hrtime(true);
        self::assertTrue($worker->process($system));
        self::assertNull($socket->receive());
        self::assertLessThanOrEqual(5_000_000_000, hrtime(true) - $started);
    }

    private function actorScope(): ScopeContext
    {
        $binding = $this->runtimeConnection()->selectOne(
            'SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton',
        );
        self::assertNotNull($binding);
        $this->app['config']->set('runtime.tenant_binding', (array) $binding);

        return $this->scope(Uuid::uuid7()->toString(), $binding->account_id);
    }

    /** @param list<string> $capabilities */
    private function admit(ScopeContext $scope, array $capabilities = ['comms.messenger.enabled']): RealtimePrincipal
    {
        $this->access = new MessengerAccess($scope, false, $capabilities);

        return $this->principal = new RealtimePrincipal($scope, bin2hex(random_bytes(32)));
    }

    protected function createTestRequest($symfonyRequest): Request
    {
        $request = parent::createTestRequest($symfonyRequest);
        // Tenant selection runs before API middleware. Never attach a session to unsigned Wire.
        if ($this->access !== null && (str_starts_with($request->getPathInfo(), '/api/v1/')
            || $request->getPathInfo() === '/broadcasting/user-auth')) {
            $request->attributes->set(MessengerAccess::class, $this->access);
            $request->attributes->set(RealtimePrincipal::class, $this->principal);
        }

        return $request;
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

    private function stageNotification(ScopeContext $scope, string $event, bool $publishRealtime = false): void
    {
        self::assertSame(1, TenantSqlTransaction::run($this->runtimeConnection(), $scope,
            fn () => $this->app->make(DispatchNotificationBatchHandler::class)->handle($scope->scopeId, [(object) [
                'source_event_id' => $event, 'recipient_id' => $scope->actorId,
                'category' => 'approval', 'is_mandatory_immediate' => true,
            ]], publishRealtime: $publishRealtime)));
    }

    private function subscribe(ReverbTestSocket $socket, string $id, string $channel): void
    {
        $auth = $this->postJson('/api/v1/realtime/auth', ['socket_id' => $id, 'channel_name' => $channel])
            ->assertOk()->json('auth');
        $socket->send('pusher:subscribe', ['channel' => $channel, 'auth' => $auth]);
        self::assertSame('pusher_internal:subscription_succeeded', $socket->receive()['event']);
    }
}
