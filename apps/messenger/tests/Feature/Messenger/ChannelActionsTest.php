<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ContentAddressedStorage;
use FlexCrm\Modules\Messenger\Application\Ports\MalwareScanner;
use FlexCrm\Modules\Messenger\Application\Ports\UploadSessions;
use FlexCrm\Modules\Messenger\Application\Ports\VaulterMediaAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\VoiceWaveforms;
use FlexCrm\Modules\Messenger\Domain\AttachmentUpload;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeChannelResources;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

final class ChannelActionsTest extends ServiceComponentTestCase
{
    /** @return array{MessengerAccess, MessengerAccess, MessengerAccess} */
    private function channelActors(): array
    {
        $this->withoutExceptionHandling([DomainProblem::class]);
        $database = $this->runtimeConnection();
        self::assertGreaterThanOrEqual(190000, (int) $database->scalar('SHOW server_version_num'));
        $binding = $database->selectOne('SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($binding);
        $this->app['config']->set('runtime.tenant_binding', (array) $binding);
        $tariff = $this->createStub(TariffGatePort::class);
        $tariff->method('hasFeature')->willReturn(true);
        $this->app->instance(ValidateTariffEntitlementStage::class, new ValidateTariffEntitlementStage($tariff));

        $company = UuidV7::generate();
        $owner = UuidV7::generate();
        $member = UuidV7::generate();
        $moderator = UuidV7::generate();
        $access = static fn (string $actor): MessengerAccess => new MessengerAccess(new ScopeContext(
            'flexcrm', $binding->account_id, $binding->incarnation, $company, ScopeMode::Scoped, [$company], $actor, UuidV7::generate(),
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $binding->resource_ref, $binding->incarnation, $binding->recovery_generation,
            ),
        ), false, [
            'comms.messenger.enabled', 'comms.channel.create', 'messenger.channel.read', 'messenger.channel.search',
            'messenger.message.post_internal', 'messenger.message.react', 'messenger.message.edit',
            'messenger.message.delete', 'messenger.channel.membership',
        ], recipientCompanies: [$owner => [$company], $member => [$company], $moderator => [$company]]);

        return [$access($owner), $access($member), $access($moderator)];
    }

    public function testOnlyAnnouncementOwnerCanManageMembershipAndRejoinClosesHistory(): void
    {
        [$owner, $member, $moderator] = $this->channelActors();
        $channel = $this->requestAs($owner, 'POST', '/api/v1/comms/channels', ['type' => 'announcement', 'title' => 'Announcements'])
            ->assertCreated()->json('data.id');
        $path = '/api/v1/comms/channels/'.$channel;
        $messages = $path.'/messages';
        $memberPath = $path.'/members/'.$member->actorId;
        $moderatorPath = $path.'/members/'.$moderator->actorId;
        $invite = ['role' => 'participant', 'history_visible' => false];
        $remove = ['role' => null, 'history_visible' => false];
        $post = fn (MessengerAccess $actor, string $body) => $this->requestAs($actor, 'POST', $messages,
            ['body' => $body, 'client_message_id' => UuidV7::generate()]);
        $resolve = fn (MessengerAccess $actor) => $this->requestAs($actor, 'POST', '/api/v1/discussions/resolve',
            ['subject' => ['type' => 'channel', 'id' => $channel]])->assertOk()->json('capabilities');

        $post($owner, 'Before invitation')->assertCreated();
        $reader = new MessengerAccess($owner->scope, false, ['comms.messenger.enabled', 'messenger.channel.read'],
            recipientCompanies: $owner->recipientCompanies);
        self::assertNotContains('membership', $resolve($reader));
        $this->requestAs($reader, 'PUT', $memberPath, $invite)->assertForbidden();
        $this->requestAs($owner, 'PUT', $memberPath, $invite)->assertNoContent();
        $this->requestAs($owner, 'PUT', $moderatorPath, ['role' => 'moderator', 'history_visible' => true])->assertNoContent();

        $ownerActions = $resolve($owner);
        $memberActions = $resolve($member);
        $moderatorActions = $resolve($moderator);
        foreach (['membership', 'add_member', 'remove_member', 'change_member_role'] as $action) {
            self::assertContains($action, $ownerActions);
            self::assertNotContains($action, $moderatorActions);
            self::assertNotContains($action, $memberActions);
        }
        self::assertContains('send', $ownerActions);
        self::assertContains('send', $moderatorActions);
        self::assertNotContains('send', $memberActions);
        self::assertContains('read', $memberActions);
        self::assertContains('reaction_state', $memberActions);
        $this->requestAs($member, 'PUT', $moderatorPath, $remove)->assertForbidden();
        $this->requestAs($moderator, 'PUT', $memberPath, $remove)->assertForbidden();
        $this->requestAs($moderator, 'PUT', $memberPath, $invite)->assertForbidden();
        $post($member, 'Not a publisher')->assertForbidden();
        $published = $post($moderator, 'New announcement')->assertCreated()->json('data.id');
        $this->requestAs($member, 'GET', $messages)->assertOk()->assertJsonPath('data.0.id', $published)
            ->assertDontSee('Before invitation')->assertDontSee('Not a publisher');
        $this->requestAs($member, 'PUT', $messages.'/'.$published.'/reactions',
            ['emoji' => '👍', 'present' => true, 'operation_id' => UuidV7::generate()])->assertOk();
        $this->requestAs($owner, 'GET', $messages)->assertOk()->assertJsonPath('data.0.reaction_summary.👍', 1);

        $this->requestAs($owner, 'PUT', $memberPath, $remove)->assertNoContent();
        $this->requestAs($member, 'GET', $messages)->assertForbidden();
        $post($owner, 'While absent')->assertCreated();
        $this->requestAs($moderator, 'PUT', $memberPath, $invite)->assertForbidden();
        $this->requestAs($owner, 'PUT', $memberPath, ['role' => 'participant', 'history_visible' => true])->assertNoContent();
        $post($owner, 'After rejoin')->assertCreated();
        $this->requestAs($member, 'GET', $messages)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.body', 'After rejoin');

        $this->app->make(MessengerTransaction::class)->run($moderator->scope,
            static function (PostgresConnection $db) use ($channel, $member): void {
                $floor = $db->table('messenger.msg_channel_history_floors')
                    ->where(['channel_id' => $channel, 'user_id' => $member->actorId]);
                self::assertFalse($floor->value('history_visible'));
                self::assertSame(0, $floor->update(['history_visible' => true]));
            });

        $reads = 0;
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$reads): void {
            if (str_contains($query->sql, 'from "messenger"."msg_channel_history_floors"') && str_contains($query->sql, '"history_visible"')) {
                ++$reads;
            }
        });
        $members = $this->requestAs($owner, 'GET', $path.'/members')->assertOk()->json('items');
        self::assertSame(1, $reads);
        $visible = array_column($members, 'history_visible', 'user_id');
        self::assertTrue($visible[$owner->actorId]);
        self::assertTrue($visible[$moderator->actorId]);
        self::assertFalse($visible[$member->actorId]);
    }

    public function testMembershipHistoryAndVersionedMessageChanges(): void
    {
        [$first, $second] = $this->channelActors();
        $owner = $first->actorId;
        $member = $second->actorId;
        $channel = $this->requestAs($first, 'POST', '/api/v1/comms/channels', ['type' => 'team_private', 'title' => 'S06 F2.5'])
            ->assertCreated()->json('data.id');
        $path = '/api/v1/comms/channels/'.$channel;
        $history = $path.'/messages';
        $transactions = $this->app->make(MessengerTransaction::class);
        $resources = $this->app->make(RealtimeChannelResources::class);
        $attachments = $this->app->make(AttachmentRepository::class);
        self::assertSame('null', $this->app->make(SpaceDefinitions::class)->get(SpaceId::from('default'))->driverOverride('broadcast'));
        $prior = 'Before membership '.UuidV7::generate();
        $previous = $this->requestAs($first, 'POST', $history, ['body' => $prior, 'client_message_id' => UuidV7::generate()])->assertCreated()->json('data');
        $previousAttachment = UuidV7::generate();
        $file = ['size' => 16, 'sha256' => hash('sha256', 'synthetic attachment'), 'mime' => 'text/plain'];
        $pointer = VaulterPointer::parse('vaulter:'.UuidV7::generate().':'.UuidV7::generate().':'.$file['sha256']);
        $transactions->run($first->scope, static function (PostgresConnection $db) use ($attachments, $previousAttachment, $channel, $previous, $first, $file, $pointer): void {
            self::seedCleanAttachment($db, $first, new AttachmentUpload($previousAttachment, $channel, $previous['id'], '', false), $file, $pointer);
            self::assertNotNull($attachments->cleanAttachment($previousAttachment));
        });
        $custody = $this->createMock(VaulterMediaAuthority::class);
        $custody->expects($this->exactly(2))->method('authorizeDownload')->with($this->isInstanceOf(MessengerAccess::class), $pointer->value());
        $this->app->instance(VaulterMediaAuthority::class, $custody);
        foreach ([ContentAddressedStorage::class, MalwareScanner::class, UploadSessions::class, VoiceWaveforms::class] as $port) {
            $this->app->instance($port, $this->createStub($port));
        }
        $download = '/api/v1/comms/attachments/';
        $this->requestAs($first, 'GET', $download.$previousAttachment)->assertOk()->assertHeader('X-Accel-Redirect', '/_internal_files/'.$pointer->objectKey($first->scope->accountId));
        $this->requestAs($first, 'PUT', $path.'/members/'.$member, ['role' => 'participant', 'history_visible' => false])->assertNoContent();
        $this->requestAs($second, 'GET', $history)->assertOk()->assertDontSee($prior);
        $this->requestAs($second, 'GET', $download.$previousAttachment)->assertForbidden()->assertHeaderMissing('X-Accel-Redirect');
        $this->requestAs($second, 'GET', $history.'/search?'.http_build_query(['q' => $prior]))->assertOk()->assertDontSee($prior);

        $message = $this->requestAs($first, 'POST', $history, ['body' => 'After membership', 'client_message_id' => UuidV7::generate()])
            ->assertCreated()->json('data');
        $transactions->run($second->scope, static function () use ($resources, $attachments, $previous, $previousAttachment, $channel, $message): void {
            self::assertSame([$message['id']], array_column($resources->delta('msg', $channel, null), 'id'));
            self::assertNull($resources->delta('msg', $channel, $previous['id']));
            self::assertSame([], $resources->delta('msg', $channel, $message['id']));
            self::assertNull($attachments->cleanAttachment($previousAttachment));
        });
        $target = $history.'/'.$message['id'];
        $this->requestAs($second, 'GET', $history)->assertOk()->assertJsonPath('data.0.id', $message['id']);
        $reaction = ['emoji' => '👍', 'present' => true, 'operation_id' => UuidV7::generate()];
        foreach ([$reaction, $reaction] as $attempt) {
            $this->requestAs($second, 'PUT', $target.'/reactions', $attempt)->assertOk();
        }
        $transactions->run($first->scope, static function (PostgresConnection $db) use ($message): void {
            self::assertSame(1, $db->table('messenger.chatom_msg_reactions')->where('message_id', $message['id'])->count());
        });
        $this->requestAs($first, 'GET', $history)->assertOk()->assertJsonPath('data.0.reaction_summary.👍', 1);
        $this->requestAs($second, 'PUT', $target.'/reactions', [...$reaction, 'present' => false, 'operation_id' => UuidV7::generate()])->assertOk();
        $this->requestAs($second, 'PUT', $target.'/reactions', $reaction)->assertOk();
        $transactions->run($first->scope, static function (PostgresConnection $db) use ($message): void {
            self::assertSame(0, $db->table('messenger.chatom_msg_reactions')->where('message_id', $message['id'])->count());
        });

        $revision = $this->requestAs($first, 'GET', $history)->assertOk()->json('data.0.revision');
        self::assertIsInt($revision);
        $this->requestAs($second, 'PATCH', $target, ['body' => 'Unauthorized edit', 'revision' => $revision])->assertForbidden();
        $edited = $this->requestAs($first, 'PATCH', $target, ['body' => 'Edited text', 'revision' => $revision])
            ->assertOk()->assertJsonPath('data.body', 'Edited text')->json('data.revision');
        self::assertGreaterThan($revision, $edited);
        $this->requestAs($first, 'PATCH', $target, ['body' => 'Stale text', 'revision' => $revision])->assertConflict();
        $this->requestAs($second, 'GET', $history.'/search?q=After%20membership')->assertOk()->assertDontSee('Edited text');
        $this->requestAs($second, 'GET', $history.'/search?q=Edited%20text')->assertOk()->assertSee('Edited text');
        $this->requestAs($first, 'DELETE', $target, ['revision' => $edited])->assertNoContent();
        $this->requestAs($second, 'GET', $history)->assertOk()->assertDontSee('Edited text');
        $this->requestAs($second, 'GET', $history.'/search?q=Edited%20text')->assertOk()->assertDontSee('Edited text');

        $oldAuthor = $this->requestAs($second, 'POST', $history, ['body' => 'Before rejoin', 'client_message_id' => UuidV7::generate()])->assertCreated()->json('data');
        $memberAttachment = UuidV7::generate();
        $upload = new AttachmentUpload($memberAttachment, $channel, $oldAuthor['id'], '', false);
        $transactions->run($second->scope, static function (PostgresConnection $db) use ($attachments, $upload, $second, $file, $pointer): void {
            self::seedCleanAttachment($db, $second, $upload, $file, $pointer);
            self::assertSame('clean', $attachments->claim($upload, $second->actorId, $second->companyId, $file)['state']);
            self::assertNotNull($attachments->cleanAttachment($upload->operationId));
        });
        $this->requestAs($second, 'GET', $download.$memberAttachment)->assertOk()->assertHeader('X-Accel-Redirect', '/_internal_files/'.$pointer->objectKey($second->scope->accountId));
        $this->requestAs($first, 'PUT', $path.'/members/'.$member, ['role' => null, 'history_visible' => false])->assertNoContent();
        $draft = ['body' => 'Draft after exclusion', 'client_message_id' => UuidV7::generate()];
        $this->requestAs($second, 'POST', $history, $draft)->assertForbidden();
        $this->requestAs($second, 'GET', $history)->assertForbidden();
        $this->requestAs($first, 'GET', $history)->assertOk()->assertDontSee($draft['body']);

        $secondChannel = $this->requestAs($first, 'POST', '/api/v1/comms/channels', ['type' => 'team_public', 'title' => 'S06 moderation'])
            ->assertCreated()->json('data.id');
        $secondPath = '/api/v1/comms/channels/'.$secondChannel;
        $old = $this->requestAs($first, 'POST', $secondPath.'/messages', ['body' => 'Visible previous history', 'client_message_id' => UuidV7::generate()])
            ->assertCreated()->json('data');
        $this->requestAs($first, 'PUT', $secondPath.'/members/'.$member, ['role' => 'moderator', 'history_visible' => true])->assertNoContent();
        $this->requestAs($second, 'GET', $secondPath.'/messages')->assertOk()->assertJsonPath('data.0.body', 'Visible previous history');
        $this->requestAs($second, 'PATCH', $secondPath.'/messages/'.$old['id'], ['revision' => $old['revision'], 'body' => 'No edit-any'])->assertForbidden();
        $this->requestAs($second, 'DELETE', $secondPath.'/messages/'.$old['id'], ['revision' => $old['revision']])->assertNoContent();
        $this->requestAs($second, 'PUT', $secondPath.'/members/'.$owner, ['role' => null, 'history_visible' => false])->assertForbidden();
        $this->requestAs($first, 'GET', $secondPath.'/messages')->assertOk()->assertDontSee('Visible previous history');

        // A rejoin always establishes a new floor, even for an old author and a history-visible invitation.
        $this->requestAs($first, 'PUT', $path.'/members/'.$member, ['role' => 'participant', 'history_visible' => true])->assertNoContent();
        $this->requestAs($second, 'GET', $history)->assertOk()->assertDontSee($prior)->assertDontSee('Edited text')->assertDontSee('Before rejoin');
        $this->requestAs($second, 'GET', $download.$memberAttachment)->assertForbidden()->assertHeaderMissing('X-Accel-Redirect');
        $transactions->run($second->scope, static function () use ($resources, $attachments, $upload, $oldAuthor, $channel): void {
            self::assertNull($resources->delta('msg', $channel, $oldAuthor['id']));
            self::assertNull($attachments->cleanAttachment($upload->operationId));
        });
        try {
            $transactions->run($second->scope, static fn () => $attachments->claim($upload, $second->actorId, $second->companyId, $file));
            self::fail('An old author reclaimed an attachment below the rejoin floor');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
        }

    }

    /** Establish an already-clean synthetic attachment independently of the upload lifecycle. */
    private static function seedCleanAttachment(PostgresConnection $db, MessengerAccess $access, AttachmentUpload $upload, array $file, VaulterPointer $pointer): void
    {
        $db->table('messenger.msg_attachment_intents')->insert([
            'id' => $upload->operationId, 'actor_id' => $access->actorId, 'company_id' => $access->companyId,
            'channel_id' => $upload->channelId, 'message_id' => $upload->messageId, 'size_bytes' => $file['size'],
            'sha256' => $file['sha256'], 'mime' => $file['mime'], 'is_voice' => false,
            'state' => 'clean', 'pointer' => $pointer->value(), 'scan_definitions' => 'synthetic',
        ]);
        $db->table('messenger.chatom_msg_attachments')->insert([
            'id' => $upload->operationId, 'message_id' => $upload->messageId, 'channel_id' => $upload->channelId,
            'actor_type' => 'user', 'actor_id' => $access->actorId, 'type' => 'file', 'size_bytes' => $file['size'],
            'state' => 'finalized', 'url' => $pointer->value(), 'storage_driver' => 'vaulter_pointer',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function requestAs(MessengerAccess $principal, string $method, string $path, ?array $payload = null): TestResponse
    {
        $request = Request::create($path, $method,
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $request->attributes->set(MessengerAccess::class, $principal);
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);

        return TestResponse::fromBaseResponse($response);
    }
}
