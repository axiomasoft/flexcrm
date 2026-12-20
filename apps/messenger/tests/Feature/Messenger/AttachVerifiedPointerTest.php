<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
use FlexCrm\Modules\Messenger\Domain\AttachmentUpload;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\ResolveFilesPointerClient;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\RetainRevisionClient;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

final class AttachVerifiedPointerTest extends ServiceComponentTestCase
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
            'messenger.message.attach', 'messenger.message.delete', 'messenger.channel.membership',
        ], recipientCompanies: [$owner => [$company], $member => [$company], $moderator => [$company]]);

        return [$access($owner), $access($member), $access($moderator)];
    }

    public function testPointerRequiresDurableBindingAndFreshAuthorization(): void
    {
        [$owner, $member] = $this->channelActors();
        $channel = $this->requestAs($owner, 'POST', '/api/v1/comms/channels', ['type' => 'team_private', 'title' => 'Attachment'])
            ->assertCreated()->json('data.id');
        $path = '/api/v1/comms/channels/'.$channel;
        $send = ['body' => 'Attachment target', 'client_message_id' => UuidV7::generate()];
        $message = $this->requestAs($owner, 'POST', $path.'/messages', $send)->assertCreated()->json('data.id');
        $id = UuidV7::generate();
        $revision = UuidV7::generate();
        $payload = ['message_id' => $message, 'operation_id' => $id,
            'node_id' => UuidV7::generate(), 'mode' => 'pin', 'revision_id' => $revision];
        $allowed = true;
        $files = $this->createStub(ResolveFilesPointerClient::class);
        $files->method('resolve')->willReturnCallback(function () use (&$allowed, $revision): array {
            self::assertSame(0, $this->runtimeConnection()->transactionLevel());
            if (!$allowed) {
                throw ResolveFilesPointerClient::denied();
            }
            return ['scan' => 'clean', 'pointerRef' => UuidV7::generate(), 'revisionId' => $revision,
                'revisionKind' => 'file', 'expiresAt' => gmdate(DATE_ATOM, time() + 30)];
        });
        $retention = $this->createMock(RetainRevisionClient::class);
        $retention->expects(self::once())->method('retain')->willReturn(UuidV7::generate());
        $this->app->instance(ResolveFilesPointerClient::class, $files);
        $this->app->instance(RetainRevisionClient::class, $retention);
        $store = $path.'/attachments';
        $view = '/api/v1/comms/attachments/'.$id;
        $this->requestAs($owner, 'POST', $store, $payload)->assertCreated()->assertJsonPath('id', $id);
        $this->requestAs($owner, 'POST', $store, $payload)->assertCreated()->assertJsonPath('id', $id);
        $this->requestAs($owner, 'POST', $store, ['revision_id' => UuidV7::generate()] + $payload)->assertStatus(409);
        $this->requestAs($owner, 'GET', $view)->assertOk()->assertJsonPath('revisionId', $revision);
        $membership = $path.'/members/'.$member->actorId;
        $this->requestAs($owner, 'PUT', $membership, ['role' => 'participant', 'history_visible' => true])->assertNoContent();
        $this->requestAs($member, 'GET', $view)->assertOk()->assertJsonPath('nodeId', $payload['node_id']);
        $allowed = false;
        $this->requestAs($member, 'GET', $view)->assertForbidden()->assertDontSee($payload['node_id']);
        $allowed = true;
        $this->requestAs($owner, 'PUT', $membership, ['role' => null, 'history_visible' => false])->assertNoContent();
        $this->requestAs($owner, 'PUT', $membership, ['role' => 'participant', 'history_visible' => false])->assertNoContent();
        $this->requestAs($member, 'GET', $view)->assertForbidden()->assertDontSee($revision);
        $repo = $this->app->make(AttachmentRepository::class);
        $tx = $this->app->make(MessengerTransaction::class);
        $tx->run($owner->scope, static function () use ($repo, $channel, $message, $id): void {
            self::assertSame([$id], array_column($repo->forMessages($channel, [$message])[$message], 'id'));
        });
    }

    public function testUploadLeaseGuardsAndQuarantine(): void
    {
        [$owner] = $this->channelActors();
        $channel = $this->requestAs($owner, 'POST', '/api/v1/comms/channels', ['type' => 'team_private', 'title' => 'Lifecycle'])
            ->assertCreated()->json('data.id');
        $message = $this->requestAs($owner, 'POST', '/api/v1/comms/channels/'.$channel.'/messages',
            ['body' => 'Lease', 'client_message_id' => UuidV7::generate()])->assertCreated()->json('data.id');
        $repo = $this->app->make(AttachmentRepository::class);
        $tx = $this->app->make(MessengerTransaction::class);
        $tx->run($owner->scope, static function () use ($repo, $channel, $message, $owner): void {
            $file = ['size' => 16, 'sha256' => hash('sha256', 'synthetic attachment'), 'mime' => 'text/plain'];
            $pointer = VaulterPointer::parse('vaulter:'.UuidV7::generate().':'.UuidV7::generate().':'.$file['sha256']);
            foreach ([true, false] as $clean) {
                $id = UuidV7::generate();
                $upload = new AttachmentUpload($id, $channel, $message, '', false);
                $claim = static fn () => $repo->claim($upload, $owner->actorId, $owner->companyId, $file);
                $lease = $claim()['lease'];
                $repo->markUncertain($id, $lease);
                $next = $claim()['lease'];
                self::assertNotSame($lease, $next);
                try {
                    $repo->finish($id, $lease, $pointer, 'current', true);
                    self::fail('An expired lease was accepted.');
                } catch (DomainProblem $failure) {
                    self::assertSame('messenger.attachment_upload_fence_lost', $failure->errorCode);
                }
                $repo->finish($id, $next, $pointer, 'current', $clean);
                self::assertSame($clean ? 'clean' : 'quarantined', $claim()['state']);
                self::assertSame($clean, $repo->cleanAttachment($id) !== null);
            }
            self::assertCount(1, $repo->forMessages($channel, [$message])[$message]);
        });
    }

    private function requestAs(MessengerAccess $principal, string $method, string $path, ?array $payload = null): TestResponse
    {
        $request = Request::create($path, $method,
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        if (isset($payload['operation_id'])) {
            $request->headers->set('Idempotency-Key', $payload['operation_id']);
        }
        $request->attributes->set(MessengerAccess::class, $principal);
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);

        return TestResponse::fromBaseResponse($response);
    }
}
