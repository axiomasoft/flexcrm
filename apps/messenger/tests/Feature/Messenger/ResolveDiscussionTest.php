<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\{EntityAclAuthority, EntityAclCache, EntityChannelRepository, MentionFanOutQueue};
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\{EntityAccessDecision, EntityReference};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Workspace\Discussions;
use Illuminate\Database\PostgresConnection;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

final class ResolveDiscussionTest extends ServiceComponentTestCase
{
    private const string DISCUSSIONS = '/api/v1/discussions';

    public function testTheSameSubjectAndSendReplayResolveToOneRowUntilAccessIsRevoked(): void
    {
        $this->withoutExceptionHandling([DomainProblem::class]);
        $database = $this->runtimeConnection();
        self::assertGreaterThanOrEqual(190000, (int) $database->scalar('SHOW server_version_num'));
        $binding = $database->selectOne('SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($binding);
        $this->app['config']->set('runtime.tenant_binding', (array) $binding);

        $company = UuidV7::generate();
        $role = UuidV7::generate();
        $actor = UuidV7::generate();
        $access = static fn (string $user): MessengerAccess => new MessengerAccess(new ScopeContext(
            'flexcrm', $binding->account_id, $binding->incarnation, $company, ScopeMode::Scoped, [$company], $user, $role,
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $binding->resource_ref, $binding->incarnation, $binding->recovery_generation,
            ),
        ), false, ['comms.messenger.enabled', 'messenger.channel.read', 'messenger.message.post_internal']);
        $principal = $access($actor);

        // These are host/owner test doubles. The kernel, tenant transaction, bindings, message and revocation use PG19.
        $tariff = $this->createStub(TariffGatePort::class);
        $tariff->method('hasFeature')->willReturn(true);
        $this->app->instance(ValidateTariffEntitlementStage::class, new ValidateTariffEntitlementStage($tariff));
        $authority = $this->createStub(EntityAclAuthority::class);
        $authority->method('evaluate')->willReturn(new EntityAccessDecision(true, false, [$actor => 'participant']));
        $this->app->instance(EntityAclAuthority::class, $authority);
        $this->app->instance(EntityAclCache::class, $this->createStub(EntityAclCache::class));
        $this->app->instance(MentionFanOutQueue::class, $this->createStub(MentionFanOutQueue::class));

        $published = [];
        $database->listen(static function (QueryExecuted $query) use (&$published): void {
            if (str_contains($query->sql, 'integration"."publish_event_v1') || str_contains($query->sql, '"integration".publish_event_v1')) {
                $published[] = $query->bindings;
            }
        });

        $task = UuidV7::generate();
        $subject = ['subject' => ['type' => 'task', 'id' => $task]];
        $resolve = self::DISCUSSIONS.'/resolve';
        $first = $this->requestAs($principal, 'POST', $resolve, $subject);
        self::assertSame(200, $first->status(), $first->getContent());
        $first->assertJsonPath('space', 'entity_discussions')->assertJsonPath('mode', 'write')
            ->assertJsonPath('accessEpoch', 1);
        $channel = $first->json('channelId');
        self::assertTrue(is_string($channel));
        $this->requestAs($principal, 'POST', $resolve, $subject)->assertOk()->assertJsonPath('channelId', $channel);

        $messages = self::DISCUSSIONS.'/task/'.$task.'/messages';
        $key = UuidV7::generate();
        $payload = ['client_message_id' => $key, 'body' => 'A saved discussion message'];
        $sent = $this->requestAs($principal, 'POST', $messages, $payload, $channel)
            ->assertCreated()->assertJsonPath('client_message_id', $key)->assertJsonPath('channel_id', $channel)->json('id');
        $lookup = $messages.'/by-client-id?client_message_id='.$key;
        $this->requestAs($principal, 'GET', $lookup, channel: $channel)->assertOk()
            ->assertJsonPath('data.id', $sent)->assertJsonPath('data.client_message_id', $key);
        $other = $access(UuidV7::generate());
        $this->requestAs($other, 'GET', $lookup, channel: $channel)->assertNotFound();
        $this->requestAs($other, 'GET', $messages, channel: $channel)->assertOk()->assertJsonMissingPath('items.0.client_message_id');
        $this->requestAs($principal, 'POST', $messages, $payload, $channel)->assertCreated()->assertJsonPath('id', $sent);
        $this->requestAs($principal, 'POST', $messages, array_replace($payload, ['body' => 'Changed body']), $channel)->assertConflict();
        $this->requestAs($principal, 'GET', $messages, channel: $channel)->assertOk()->assertJsonCount(1, 'items');
        $this->requestAs($principal, 'PUT', self::DISCUSSIONS.'/task/'.$task.'/watermark', ['message_id' => $sent], $channel)->assertNoContent();
        $this->requestAs($principal, 'POST', $resolve, $subject)->assertOk()->assertJsonPath('lastReadMessageId', $sent);

        self::assertSame(['comms.entity_discussion.created', 'comms.message.posted'], array_column($published, 3));
        foreach ($published as $event) {
            self::assertSame($actor, $event[11]);
            self::assertSame($role, $event[12]);
            self::assertMatchesRegularExpression('/^00-[a-f0-9]{32}-[a-f0-9]{16}-00$/', $event[16]);
        }

        $this->checkWorkspaceReplay($principal, $task, $channel, $payload, $sent);

        $version = $this->app->make(MessengerTransaction::class)->run($principal->scope,
            fn () => $this->app->make(EntityChannelRepository::class)->rotate($company, new EntityReference('task', $task), $actor, 1));
        self::assertSame(2, $version);

        $this->requestAs($principal, 'POST', $resolve, $subject)->assertForbidden()->assertJsonMissingPath('channelId');
        $this->requestAs($principal, 'GET', $messages, channel: $channel)->assertForbidden()->assertJsonMissingPath('items');
        $this->requestAs($principal, 'POST', $messages, $payload, $channel)->assertForbidden()->assertJsonMissingPath('id');
        $this->requestAs($principal, 'GET', $lookup, channel: $channel)->assertNotFound()->assertJsonMissingPath('data');
    }

    private function checkWorkspaceReplay(MessengerAccess $principal, string $task, string $channel, array $payload, string $sent): void
    {
        $transactions = $this->app->make(MessengerTransaction::class);
        $company = $principal->companyId;
        $actor = $principal->actorId;
        $legacy = static fn (string $id, array $request): array => $transactions->run($principal->scope,
            static fn (PostgresConnection $db) => (new Discussions($db))->handle($company, $actor,
                [['kind' => 'task', 'id' => $id, 'title' => 'S06']], 'send',
                ['text' => $request['body'], 'client_id' => $request['client_message_id']])['messages']->all());
        $check = static function (string $id, string $message) use ($transactions, $principal): void {
            $transactions->run($principal->scope, static function (PostgresConnection $db) use ($id, $message): void {
                self::assertSame(1, (int) $db->table('messenger.entity_channels')->where('chatom_channel_id', $id)->value('active_msg_count'));
                self::assertSame(1, $db->table('messenger.msg_search_index')->where('chatom_channel_id', $id)->where('message_id', $message)->count());
            });
        };

        // Messenger first, then the same operation through the old Workspace API.
        self::assertSame([$sent], array_column($legacy($task, $payload), 'id'));
        $check($channel, $sent);

        // Workspace first, both for a fresh subject and for an older binding with a distinct channel ID.
        foreach ([false, true] as $priorBinding) {
            $id = UuidV7::generate();
            $expected = $id;
            if ($priorBinding) {
                $expected = $transactions->run($principal->scope, function () use ($company, $actor, $id): string {
                    $ref = new EntityReference('task', $id);
                    $bindings = $this->app->make(EntityChannelRepository::class);
                    $bindings->lockProvisioning($company, $ref);
                    $separate = $this->app->make(SpaceChatGateway::class)->createEntityChannel($actor);

                    return $bindings->create($company, $ref, $separate)->channelId;
                });
                self::assertNotSame($id, $expected);
            }
            $request = ['client_message_id' => UuidV7::generate(), 'body' => 'From Workspace'];
            $rows = $legacy($id, $request);
            self::assertCount(1, $rows);
            $check($expected, $rows[0]->id);
            $this->requestAs($principal, 'POST', self::DISCUSSIONS.'/resolve', ['subject' => ['type' => 'task', 'id' => $id]])
                ->assertOk()->assertJsonPath('channelId', $expected);
            $this->requestAs($principal, 'POST', self::DISCUSSIONS.'/task/'.$id.'/messages', $request, $expected)
                ->assertCreated()->assertJsonPath('id', $rows[0]->id);
            $check($expected, $rows[0]->id);
        }
    }

    private function requestAs(MessengerAccess $principal, string $method, string $path, ?array $payload = null, ?string $channel = null): TestResponse
    {
        $headers = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        if ($channel !== null) {
            $headers['HTTP_X_DISCUSSION_CHANNEL'] = $channel;
        }
        $request = Request::create($path, $method, server: $headers,
            content: $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $request->attributes->set(MessengerAccess::class, $principal);
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);

        return TestResponse::fromBaseResponse($response);
    }
}
