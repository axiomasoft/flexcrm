<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Client\{WireClient, WireTransportException, WireTransportInterface};
use FlexChassis\Wire\Signing\{NonceReplayStoreInterface, WireHeaderConfig};
use FlexChassis\Wire\{WireOperation, WireProtocol, WireRequest, WireResponse, WireResult};
use FlexCrm\Modules\Messenger\Application\Ports\{ChannelRepository, ChatGateway, MessengerTransaction};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\{MessengerWire, ReadProjectWriteScopeClient};
use FlexCrm\Modules\Messenger\Presentation\Wire\ApplyProjectFenceHandler;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeChannelAccess;
use FlexCrm\Modules\Notifications\Domain\RealtimePrincipal;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/ProjectWireAdmissionTest.php';

final class ProjectSpaceScopeTest extends ServiceComponentTestCase
{
    use ProjectWireFixture;

    private const string CHANNELS = '/api/v1/comms/channels';

    private array $requests = [];
    private bool $readable = true;
    private bool $writable = true;
    private array $actionDecisions = [];
    private bool $unavailable = false;
    private int $epoch = 7;
    private ?Closure $afterDecision = null;
    private string $channel;

    public function testRacingOwnersUseOnePhysicalChannelAndRoster(): void
    {
        $first = UuidV7::generate();
        $second = UuidV7::generate();
        $contended = false;
        $db = $this->runtimeConnection();
        $db->beforeExecuting(function (string $sql) use ($second, &$contended): void {
            if (!$contended && str_contains($sql, 'channel_scopes') && str_contains($sql, 'project_id')) {
                $contended = true;
                self::assertSame('409', $this->compete($second, $this->body));
            }
        });
        $created = $this->command($first, $this->body);
        self::assertTrue($contended);
        self::assertSame(200, $created->status);
        self::assertTrue($created->data->created);
        $channel = $created->data->channelId;
        $retry = $this->command($first, $this->body);
        self::assertTrue($retry->replayed);
        self::assertEquals($created->data, $retry->data);
        $other = $this->command($second, $this->body);
        self::assertFalse($other->data->created);
        self::assertSame($channel, $other->data->channelId);
        $this->local(function (Connection $db) use ($channel): void {
            $scope = $db->table('messenger.channel_scopes')->where('project_id', $this->body['projectId'])->sole();
            self::assertSame($channel, $scope->chatom_channel_id);
            self::assertSame('company_private', $scope->visibility_scope);
            self::assertSame('team_private', $scope->channel_kind);
            $chat = $db->table('messenger.chatom_msg_channels')->where('title', $this->body['title'])->sole();
            self::assertSame($channel, $chat->id);
            self::assertSame('team_private', $chat->type);
            self::assertEqualsCanonicalizing($this->body['memberUserIds'], $db->table('messenger.chatom_msg_members')
                ->where('channel_id', $channel)->whereNull('left_at')->pluck('actor_id')->all());
            self::assertTrue($db->scalar(<<<'SQL'
                SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'messenger.channel_scopes'::regclass AND contype = 'f'
                    AND confrelid = 'messenger.chatom_msg_channels'::regclass AND convalidated)
                SQL));
            self::assertTrue($db->scalar("SELECT indisvalid AND indisready AND indisunique FROM pg_catalog.pg_index
                WHERE indexrelid = 'messenger.channel_scopes_company_project_uidx'::regclass"));
            self::assertTrue($db->scalar("SELECT convalidated FROM pg_catalog.pg_constraint
                WHERE conrelid = 'messenger.channel_scopes'::regclass AND conname = 'channel_scopes_project_private'"));
            $channels = $this->app->make(ChannelRepository::class);
            self::assertNull($channels->forMember($channel, $this->owner->actorId));
            self::assertSame([], $channels->listForMember($this->owner->actorId, null));
            $db->table('messenger.chatom_msg_members')->where('channel_id', $channel)
                ->where('actor_id', $this->owner->actorId)->update(['left_at' => now()]);
        });
        self::assertSame(409, $this->command($first, $this->body)->status);
        self::assertSame(409, $this->command(UuidV7::generate(), $this->body)->status);
        self::assertSame(1, $this->local(fn ($db) => $db->table('messenger.chatom_msg_channels')->where('title', $this->body['title'])->count()));
    }

    public function testOwnerAndMembershipAreBothRequiredForEveryProjectSurface(): void
    {
        $this->provision();
        $url = self::CHANNELS.'/'.$this->channel.'/messages';
        $send = ['body' => 'private history', 'client_message_id' => UuidV7::generate()];
        $this->http($url, $send)->assertCreated();
        $this->http($url)->assertOk()->assertJsonPath('data.0.body', $send['body']);
        $this->http(self::CHANNELS)->assertOk()->assertJsonPath('data.0.id', $this->channel);
        $this->http('/api/v1/discussions/resolve', ['subject' => ['type' => 'channel', 'id' => $this->channel]])
            ->assertOk()->assertJsonPath('capabilities', ['read', 'send', 'members']);
        self::assertSame(['project.channel.send', 'project.channel.read', 'project.channel.read', 'project.channel.read', 'project.channel.send'],
            array_column($this->requests, 'action'));
        self::assertSame(7, $this->requests[4]['expectedEpoch']);
        $this->checkRealtime(1, true);
        $this->checkRealtime(2, false);
        $this->http('/api/v1/comms/sync/bootstrap', ['channels' => [$this->channel => ['acl_version' => 1]]])
            ->assertOk()->assertJsonPath('channels.'.$this->channel.'.status', 'delta');
        $this->http('/api/v1/comms/sync/bootstrap', ['channels' => [$this->channel => ['acl_version' => 2]]])
            ->assertOk()->assertJsonPath('channels.'.$this->channel.'.status', 'revoked')->assertDontSee($send['body']);

        $this->writable = false;
        $this->http($url, $send)->assertForbidden()->assertDontSee($send['body']);
        $this->http('/api/v1/discussions/resolve', ['subject' => ['type' => 'channel', 'id' => $this->channel]])
            ->assertOk()->assertJsonPath('mode', 'readonly');
        $this->readable = false;
        $this->http($url)->assertForbidden()->assertDontSee($send['body']);
        $this->http($url.'/by-client-id?client_message_id='.$send['client_message_id'])->assertNotFound()->assertDontSee($send['body']);
        $this->http(self::CHANNELS)->assertOk()->assertDontSee($this->channel);
        $this->checkRealtime(1, false);
        $this->unavailable = true;
        $this->http($url)->assertStatus(503)->assertDontSee($send['body']);
        $this->http($url, $send)->assertStatus(503);
        $this->unavailable = false;
        $this->readable = $this->writable = true;
        $noProof = new MessengerAccess($this->owner->scope, false, $this->owner->capabilities);
        $requests = count($this->requests);
        $this->http('/api/v1/comms/sync/bootstrap', ['channels' => [$this->channel => ['acl_version' => 1]]], $noProof)
            ->assertOk()->assertJsonPath('channels.'.$this->channel.'.status', 'revoked')->assertDontSee($send['body']);
        $this->http($url, null, $noProof)->assertForbidden();
        $this->http($url, $send, $noProof)->assertForbidden();
        $this->local(function (Connection $db): void {
            try {
                $this->app->make(ChatGateway::class)->messages($this->owner->actorId, $this->channel, null);
                self::fail('Unverified SDK history reached a project channel.');
            } catch (DomainProblem $e) {
                self::assertSame(403, $e->httpStatus());
            }
            $db->table('messenger.channel_scopes')->where('chatom_channel_id', $this->channel)->update(['project_id' => null]);
        });
        $this->http($url)->assertForbidden()->assertDontSee($send['body']);
        $this->http($url, $send)->assertForbidden();
        $this->local(function (Connection $db): void {
            $db->table('messenger.channel_scopes')->where('chatom_channel_id', $this->channel)->update(['project_id' => $this->body['projectId']]);
            $db->table('messenger.chatom_msg_members')->where('channel_id', $this->channel)
                ->where('actor_id', $this->owner->actorId)->update(['left_at' => now()]);
        });
        $this->http($url)->assertForbidden()->assertDontSee($send['body']);
        $this->http($url, $send)->assertForbidden();
        self::assertSame($requests, count($this->requests));
        self::assertSame(1, $this->messageCount());
    }

    public function testFenceWinsAfterTheOwnerDecisionAndBeforeTheMessageLock(): void
    {
        $this->provision();
        $url = self::CHANNELS.'/'.$this->channel.'/messages';
        $fence = $this->fence('revoke');
        $observed = null;
        $this->afterDecision = function () use ($fence, &$observed): void {
            $observed = $this->compete($fence['operationId'], $fence, ApplyProjectFenceHandler::PATH);
        };
        $this->http($url, ['body' => 'lost race', 'client_message_id' => UuidV7::generate()])->assertForbidden();
        self::assertSame('200', $observed);
        self::assertSame(0, $this->messageCount());
        $this->afterDecision = null;
        $this->http($url, ['body' => 'stale epoch', 'client_message_id' => UuidV7::generate()])->assertForbidden();
        $this->http($url)->assertForbidden();
        $this->epoch = 8;
        $this->http($url, ['body' => 'new authority', 'client_message_id' => UuidV7::generate()])->assertCreated();
        self::assertSame(1, $this->messageCount());
    }

    public function testMessageWinsThenArchiveReplayPreservesAuthorizedReadOnlyHistory(): void
    {
        $this->provision();
        $url = self::CHANNELS.'/'.$this->channel.'/messages';
        $fence = $this->fence('archive');
        $observed = null;
        $this->runtimeConnection()->beforeExecuting(function (string $sql) use ($fence, &$observed): void {
            if ($observed === null && str_contains($sql, 'insert into') && str_contains($sql, 'chatom_msg_messages')) {
                $observed = $this->compete($fence['operationId'], $fence, ApplyProjectFenceHandler::PATH);
            }
        });
        $message = ['body' => 'before archive', 'client_message_id' => UuidV7::generate()];
        $this->http($url, $message)->assertCreated();
        self::assertSame('409', $observed);
        self::assertSame(1, $this->messageCount());
        self::assertSame(200, $this->command($fence['operationId'], $fence, ApplyProjectFenceHandler::PATH)->status);
        self::assertTrue($this->command($fence['operationId'], $fence, ApplyProjectFenceHandler::PATH)->replayed);
        $this->epoch = 8;
        $this->http($url, $message)->assertForbidden();
        $this->http($url, ['body' => 'after archive', 'client_message_id' => UuidV7::generate()])->assertForbidden();
        $this->http($url)->assertOk()->assertJsonPath('data.0.body', $message['body']);
        $this->http('/api/v1/discussions/resolve', ['subject' => ['type' => 'channel', 'id' => $this->channel]])
            ->assertOk()->assertJsonPath('mode', 'readonly')->assertJsonPath('accessEpoch', 2);
        $this->checkRealtime(1, false);
        $this->checkRealtime(2, true);
        self::assertSame(1, $this->messageCount());
        self::assertSame(['project.channel.send'], array_values(array_filter(array_column($this->requests, 'action'),
            static fn ($value) => $value === 'project.channel.send')));
    }

    public function testActionSpecificOwnerGrantsCannotBeReplacedBySendOrAStaleRead(): void
    {
        $this->provision();
        $path = self::CHANNELS.'/'.$this->channel;
        $message = $this->http($path.'/messages', ['body' => 'Original', 'client_message_id' => UuidV7::generate()])
            ->assertCreated()->json('data');
        $target = $path.'/messages/'.$message['id'];
        $member = $this->body['memberUserIds'][1];
        $access = new MessengerAccess($this->owner->scope, false, [...$this->owner->capabilities,
            'messenger.message.edit', 'messenger.message.delete', 'messenger.message.react', 'messenger.channel.membership'],
            $this->owner->wireClaims, [$member => [$this->owner->companyId]]);
        $commands = [
            ['edit', $target, 'PATCH', ['body' => 'Edited', 'revision' => $message['revision']]],
            ['delete', $target, 'DELETE', ['revision' => $message['revision']]],
            ['react', $target.'/reactions', 'PUT', ['emoji' => '👍', 'present' => true, 'operation_id' => UuidV7::generate()]],
            ['membership', $path.'/members/'.$member, 'PUT', ['role' => null, 'history_visible' => false]],
        ];
        foreach ($commands as [$action, $url, $method, $body]) {
            $before = count($this->requests);
            $this->http($url, $body, $access, $method)->assertForbidden();
            $grants = array_slice($this->requests, $before);
            self::assertSame(['project.channel.read', 'project.channel.'.$action], array_column($grants, 'action'));
            self::assertSame(7, $grants[1]['expectedEpoch']);
            if ($action === 'membership') {
                self::assertSame($member, $grants[1]['targetActorId']);
                self::assertNull($grants[1]['targetRole']);
            }
        }
        $this->actionDecisions = array_fill_keys(array_map(static fn ($c) => 'project.channel.'.$c[0], $commands), true);
        $fence = $this->fence('revoke');
        $this->afterDecision = function () use ($fence): void {
            $this->afterDecision = null;
            self::assertSame('200', $this->compete($fence['operationId'], $fence, ApplyProjectFenceHandler::PATH));
        };
        foreach ($commands as [$_, $url, $method, $body]) {
            $this->http($url, $body, $access, $method)->assertForbidden();
        }
        self::assertSame(1, $this->messageCount());
        $this->epoch = 8;
        $this->http($path.'/messages', null, $access)->assertOk()->assertJsonPath('data.0.body', 'Original');
    }

    private function provision(): void
    {
        $this->channel = $this->command(UuidV7::generate(), $this->body)->data->channelId;
        $keys = new MountedWireKeys(new FileSecrets($this->keys));
        $headers = new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm', 'messenger'], 'central', 'Context-Sig', 'company_id', 'company_mode');
        $wire = new WireProtocol($headers, $keys, nonceStore: new class implements NonceReplayStoreInterface {
            private array $seen = [];

            public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
            {
                if (isset($this->seen[$nonce])) {
                    return false;
                }

                return $this->seen[$nonce] = true;
            }
        });
        $owner = function (WireRequest $request, string $audience, int $timeout) use ($wire): WireResponse {
            self::assertSame(0, $this->runtimeConnection()->transactionLevel());
            self::assertSame('crm', $audience);
            self::assertGreaterThan(0, $timeout);
            $call = $wire->verifyRequest($request, new WireOperation('projects.workspace.read_write_scope',
                'POST', '/internal/v1/projects/read-write-scope', mutation: false));
            foreach (['account_id', 'company_id', 'actor_id', 'active_role_id', 'active_role_slug',
                'access_epoch', 'org_epoch', 'role_revision', 'policy_epoch', 'issuer_cell', 'audience_cell'] as $name) {
                self::assertSame($this->owner->wireClaims[$name], $call->context->claims()[$name]);
            }
            $body = $call->payload();
            self::assertSame($this->body['projectId'], $body->projectId);
            self::assertSame($this->channel, $body->resourceId);
            self::assertContains($body->action, ['project.channel.read', 'project.channel.send', 'project.channel.edit', 'project.channel.delete', 'project.channel.react', 'project.channel.membership']);
            $this->requests[] = (array) $body;
            if ($this->unavailable) {
                throw WireTransportException::unavailable();
            }
            $decision = $body->action === 'project.channel.read' ? ['readable' => $this->readable] : ['writable' => $this->actionDecisions[$body->action] ?? ($body->action === 'project.channel.send' && $this->writable)];
            $response = $wire->response($call, WireResult::applied((object) ($decision + ['aclEpoch' => $this->epoch, 'projectVersion' => 12])));
            if ($this->afterDecision !== null) {
                ($this->afterDecision)();
            }

            return $response;
        };
        $transport = new class($owner) implements WireTransportInterface {
            public function __construct(private Closure $owner) {}

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                return ($this->owner)($request, $audienceCell, $timeoutMs);
            }
        };
        $client = new WireClient(new WireProtocol(MessengerWire::headers(), $keys), $transport, $this->app['db']->getConnections(...));
        $this->app->instance(ReadProjectWriteScopeClient::class, new ReadProjectWriteScopeClient($client));
    }

    private function local(Closure $work): mixed
    {
        return $this->app->make(MessengerTransaction::class)->run($this->owner->scope, $work);
    }

    private function messageCount(): int
    {
        return $this->local(fn ($db) => $db->table('messenger.chatom_msg_messages')->where('channel_id', $this->channel)->count());
    }

    private function checkRealtime(int $version, bool $expected): void
    {
        $request = $this->app['request'];
        $request->attributes->set(MessengerAccess::class, $this->owner);
        $principal = new RealtimePrincipal($this->owner->scope, 'project-session');
        try {
            $allowed = $this->app->make(RealtimeChannelAccess::class)->allows($principal, [
                'type' => 'msg', 'id' => $this->channel, 'version' => $version, 'account' => $principal->accountHex,
            ]);
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            $allowed = false;
        }
        self::assertSame($expected, $allowed);
    }

    private function http(string $path, ?array $payload = null, ?MessengerAccess $access = null, ?string $method = null): TestResponse
    {
        $request = Request::create($path, $method ?? ($payload === null ? 'GET' : 'POST'),
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $request->attributes->set(MessengerAccess::class, $access ?? $this->owner);
        if ($path === '/api/v1/comms/sync/bootstrap') {
            $request->attributes->set(RealtimePrincipal::class, new RealtimePrincipal($this->owner->scope, 'project-session'));
        }
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response);
    }

    private function fence(string $decision): array
    {
        return ['projectId' => $this->body['projectId'], 'resourceId' => $this->channel,
            'operationId' => UuidV7::generate(), 'nextEpoch' => 8, 'decision' => $decision];
    }
}
