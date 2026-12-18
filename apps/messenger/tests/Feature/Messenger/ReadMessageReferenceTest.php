<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\{WireOperation, WireProtocol, WireResponse, WireOutcome};
use FlexCrm\Modules\Messenger\MessengerModuleManifest;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use Illuminate\Foundation\Application;
use FlexCrm\Modules\Messenger\Application\Actions\ReadMessageReferenceAction;
use FlexCrm\Modules\Messenger\Application\Dtos\ReadMessageReferenceInput;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\{EntityAclAuthority, EntityAclCache, EntityChannelRepository, MentionFanOutQueue};
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\{EntityAccessDecision, EntityReference};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

final class ReadMessageReferenceTest extends ServiceComponentTestCase
{
    private MessengerAccess $owner;
    private MessengerAccess $reader;
    private string $entitlementKeys;

    public function createApplication(): Application
    {
        $this->entitlementKeys = sys_get_temp_dir().'/f23-entitlement-'.bin2hex(random_bytes(12));
        $previous = getenv('MESSENGER_ENTITLEMENT_KEY_DIR');
        putenv('MESSENGER_ENTITLEMENT_KEY_DIR='.$this->entitlementKeys);
        try {
            return parent::createApplication();
        } finally {
            putenv($previous === false ? 'MESSENGER_ENTITLEMENT_KEY_DIR' : 'MESSENGER_ENTITLEMENT_KEY_DIR='.$previous);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutExceptionHandling([DomainProblem::class]);
        $database = $this->runtimeConnection();
        self::assertGreaterThanOrEqual(190000, (int) $database->scalar('SHOW server_version_num'));
        $binding = $database->selectOne('SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($binding);
        $this->app['config']->set('runtime.tenant_binding', (array) $binding);
        $this->publishEntitlement($binding->account_id);
        $tariff = $this->createStub(TariffGatePort::class);
        $tariff->method('hasFeature')->willReturn(true);
        $tariff->method('requireFeature')->willReturn(new EntitlementDecision(1));
        $this->app->instance(ValidateTariffEntitlementStage::class, new ValidateTariffEntitlementStage($tariff));

        $company = UuidV7::generate();
        $owner = UuidV7::generate();
        $reader = UuidV7::generate();
        $access = static fn (string $actor, array $extra): MessengerAccess => new MessengerAccess(new ScopeContext(
            'flexcrm', $binding->account_id, $binding->incarnation, $company, ScopeMode::Scoped, [$company], $actor, UuidV7::generate(),
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
            activeRoleSlug: 'auditor', scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $binding->resource_ref, $binding->incarnation, $binding->recovery_generation,
            ),
        ), false, ['comms.messenger.enabled', 'messenger.channel.read', ...$extra],
            recipientCompanies: [$owner => [$company], $reader => [$company]]);
        $this->owner = $access($owner, ['comms.channel.create', 'messenger.channel.membership',
            'messenger.message.post_internal', 'messenger.message.delete']);
        $this->reader = $access($reader, []);
    }

    private function publishEntitlement(string $account): void
    {
        $config = $this->app['config'];
        TestGuardConfig::forPrefix('flexcrm')->assertEnvironmentAndHost($config->get('database.redis.central.host'));
        $config->set('database.redis.central.prefix', basename($this->entitlementKeys).':');
        mkdir($this->entitlementKeys, 0700);
        $pair = sodium_crypto_sign_keypair();
        file_put_contents($this->entitlementKeys.'/keys.json', json_encode(['keys' => ['test' => [
            'status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ]]], JSON_THROW_ON_ERROR));
        $now = time();
        $jcs = new JcsCanonicalizer();
        $snapshot = ['schema_version' => 1, 'account_id' => $account, 'policy_epoch' => 1, 'key_id' => 'test', 'signing_alg' => 'Ed25519',
            'features' => ['comms.messenger.enabled' => true], 'limits' => (object) [],
            'issued_at' => date(DATE_ATOM, $now), 'expires_at' => date(DATE_ATOM, $now + 300)];
        $snapshot['signature_ed25519'] = base64_encode(sodium_crypto_sign_detached(
            'flexcrm:entitlement_snapshot:v1:'.$jcs->canonicalizeValue($snapshot), sodium_crypto_sign_secretkey($pair),
        ));
        sodium_memzero($pair);
        $redis = $this->app->make('redis')->connection('central');
        $redis->setex('ent:snap:v1:'.$account, 300, $jcs->canonicalizeValue($snapshot));
        $redis->setex('ent:epoch:v1:'.$account, 300, '1');
    }

    protected function tearDown(): void
    {
        if (isset($this->entitlementKeys) && is_dir($this->entitlementKeys)) {
            unlink($this->entitlementKeys.'/keys.json');
            rmdir($this->entitlementKeys);
        }
        parent::tearDown();
    }

    public function test_private_channel_membership_floor_and_deletion_apply_to_references_and_task_links(): void
    {
        $base = '/api/v1/comms/channels';
        $channel = $this->requestAs($this->owner, 'POST', $base, ['type' => 'team_private', 'title' => 'S06 F2.3'])
            ->assertCreated()->json('data.id');
        $messages = $base.'/'.$channel.'/messages';
        $membership = $base.'/'.$channel.'/members/'.$this->reader->actorId;
        $send = fn () => $this->requestAs($this->owner, 'POST', $messages,
            ['body' => 'Private message', 'client_message_id' => UuidV7::generate()])->assertCreated()->json('data.id');
        $before = $send();
        $this->requestAs($this->owner, 'PUT', $membership, ['role' => 'participant', 'history_visible' => false])->assertNoContent();
        $this->requestAs($this->reader, 'GET', $messages.'/'.$before.'/task-links')->assertNotFound()->assertJsonMissingPath('data')->assertJsonMissingPath('source');

        $id = $send();
        $read = $this->app->make(ReadMessageReferenceAction::class);
        $input = new ReadMessageReferenceInput('messenger', $channel, $id);
        $proof = $read->execute($this->reader, $input);
        self::assertSame($input->source(), $proof['source']);
        self::assertGreaterThan(0, $proof['accessEpoch']);
        self::assertSame(['source', 'accessEpoch', 'projectId'], array_keys($proof));
        $revision = $this->requestAs($this->owner, 'GET', $messages)->assertOk()->json('data.0.revision');
        $this->requestAs($this->owner, 'DELETE', $messages.'/'.$id, ['revision' => $revision])->assertNoContent();
        $this->requestAs($this->reader, 'GET', $messages.'/'.$id.'/task-links')->assertNotFound()->assertJsonMissingPath('data')->assertJsonMissingPath('source');

        $last = $send();
        $this->requestAs($this->owner, 'PUT', $membership, ['role' => null, 'history_visible' => false])->assertNoContent();
        $this->requestAs($this->reader, 'GET', $messages.'/'.$last.'/task-links')->assertNotFound()->assertJsonMissingPath('data')->assertJsonMissingPath('source');
    }

    public function test_discussion_reference_is_bound_to_subject_and_current_subscription(): void
    {
        $authority = $this->createStub(EntityAclAuthority::class);
        $authority->method('evaluate')->willReturn(new EntityAccessDecision(true, false, [$this->owner->actorId => 'participant']));
        $this->app->instance(EntityAclAuthority::class, $authority);
        $this->app->instance(EntityAclCache::class, $this->createStub(EntityAclCache::class));
        $this->app->instance(MentionFanOutQueue::class, $this->createStub(MentionFanOutQueue::class));

        $subject = new EntityReference('task', UuidV7::generate());
        $path = '/api/v1/discussions/task/'.$subject->id.'/messages';
        $message = $this->requestAs($this->owner, 'POST', $path, ['body' => 'Private discussion', 'client_message_id' => UuidV7::generate()])
            ->assertCreated()->json();
        $read = $this->app->make(ReadMessageReferenceAction::class);
        $input = $read->forSubject($this->owner, $subject, $message['id']);
        self::assertSame($message['channel_id'], $input->channelId);
        $proof = $read->execute($this->owner, $input);
        self::assertSame(['type' => 'task', 'id' => $subject->id], $proof['subject']);
        self::assertSame('entity_discussions', $proof['source']['space']);
        self::assertStringNotContainsString('Private discussion', json_encode($proof, JSON_THROW_ON_ERROR));
        $this->requestAs($this->owner, 'GET', '/api/v1/discussions/task/'.UuidV7::generate().'/messages/'.$message['id'].'/task-links')
            ->assertNotFound()->assertJsonMissingPath('data')->assertJsonMissingPath('source');

        $epoch = $this->app->make(MessengerTransaction::class)->run($this->owner->scope,
            fn () => $this->app->make(EntityChannelRepository::class)->rotate($this->owner->companyId, $subject,
                $this->owner->actorId, $proof['accessEpoch']));
        self::assertGreaterThan($proof['accessEpoch'], $epoch);
        $this->requestAs($this->owner, 'GET', $path.'/'.$message['id'].'/task-links')->assertNotFound()->assertJsonMissingPath('data')->assertJsonMissingPath('source');
    }

    public function test_signed_crm_read_enters_bound_tenant_once_and_rejects_replay(): void
    {
        $channel = $this->requestAs($this->owner, 'POST', '/api/v1/comms/channels', ['type' => 'team_private', 'title' => 'Signed source'])
            ->assertCreated()->json('data.id');
        $message = $this->requestAs($this->owner, 'POST', '/api/v1/comms/channels/'.$channel.'/messages',
            ['body' => 'Private signed source', 'client_message_id' => UuidV7::generate()])->assertCreated()->json('data.id');
        $keys = sys_get_temp_dir().'/f23-reference-'.bin2hex(random_bytes(8));
        mkdir($keys, 0700);
        try {
            foreach (['crm', 'messenger', 'files'] as $cell) {
                file_put_contents($keys.'/'.$cell.'.json', json_encode(['active' => 'current', 'keys' => ['current' => base64_encode(random_bytes(32))]], JSON_THROW_ON_ERROR));
            }
            $this->app['config']->set('messenger.wire_key_directory', $keys);
            $source = (new ReadMessageReferenceInput('messenger', $channel, $message))->source();
            $scope = $this->owner->scope;
            $claims = ['issuer_cell'=>'crm','audience_cell'=>'messenger','account_id'=>$scope->accountId,'incarnation'=>$scope->incarnation,
                'company_id'=>$scope->scopeId,'company_mode'=>'scoped','actor_id'=>$scope->actorId,'active_role_id'=>$scope->activeRoleId,
                'active_role_slug'=>$scope->activeRoleSlug,'role_revision'=>1,'access_epoch'=>1,'org_epoch'=>1,'policy_epoch'=>1,
                'issued_at_unix_ms'=>0,'nonce'=>str_repeat('0',32),'hop_count'=>0];
            $signed = function (array $changes = []) use ($claims, $source, $keys): array {
                $identity = $changes + $claims;
                $sender = new WireProtocol(new WireHeaderConfig('FlexCrm', $identity['issuer_cell'], ['central','crm','files','messenger','feed','ai'],
                    'central', 'Context-Sig', 'company_id', 'company_mode'), new MountedWireKeys(new FileSecrets($keys)));
                $raw = $sender->request(new WireOperation(MessengerModuleManifest::READ_MESSAGE_REFERENCE_OPERATION, 'POST',
                    MessengerModuleManifest::READ_MESSAGE_REFERENCE_PATH, mutation:false), WireContext::fromClaims($identity,$sender->headers),
                    UuidV7::generate(),null,json_encode($source,JSON_THROW_ON_ERROR),2000,'00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');
                $request = Request::create('https://localhost'.$raw->path, $raw->method, content:$raw->body);
                $request->headers->add($raw->headers);
                return [$request,$sender,$raw];
            };
            $send = function (Request $request) {
                $kernel = $this->app->make(Kernel::class);
                $response = $kernel->handle($request);
                $kernel->terminate($request,$response);
                self::assertSame(ContextKind::Missing,$this->app->make(TenantRuntime::class)->current()->kind);
                return $response;
            };
            [$request,$sender,$raw] = $signed();
            $repeat = clone $request;
            $this->withExceptionHandling();
            $reported = [];
            $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(static function (\Throwable $error) use (&$reported): void {
                $reported[] = $error::class.': '.$error->getMessage().' at '.$error->getFile().':'.$error->getLine();
            });
            $reply = $send($request);
            self::assertSame(200,$reply->getStatusCode(),(string)$reply->getContent().' '.implode('; ', $reported));
            $verified = $sender->verifyResponse($raw,'messenger',new WireResponse($reply->getStatusCode(),$reply->headers->all(),(string)$reply->getContent()));
            self::assertSame(WireOutcome::Applied,$verified->result->outcome);
            self::assertEqualsCanonicalizing($source,(array)$verified->result->data->source);
            self::assertSame(1,$verified->result->data->principalAccessEpoch);
            self::assertSame(409,$send($repeat)->getStatusCode());
            foreach ([['issuer_cell'=>'files'],['audience_cell'=>'files'],['account_id'=>UuidV7::generate()],['company_id'=>UuidV7::generate()]] as $changes) {
                [$request] = $signed($changes);
                self::assertContains($send($request)->getStatusCode(),[403,404]);
            }
        } finally {
            foreach (glob($keys.'/*.json') as $path) unlink($path);
            rmdir($keys);
        }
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
