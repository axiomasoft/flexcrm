<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Testing\{ServiceComponentTestCase, TestGuardConfig};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

final class WorkspaceChannelIsolationTest extends ServiceComponentTestCase
{
    private const string COMPANY = '0194f3a0-0005-7000-8000-000000000006';
    private const string ACTOR = '0194f3a0-0004-7000-8000-000000000005';
    private const string ROLE = '0194f3a0-0006-7000-8000-000000000007';
    private const string CHANNELS = '/api/v1/comms/channels';

    private string $keys;

    public function createApplication(): Application
    {
        $this->keys = sys_get_temp_dir().'/workspace-'.bin2hex(random_bytes(12));
        $previous = getenv('MESSENGER_ENTITLEMENT_KEY_DIR');
        putenv('MESSENGER_ENTITLEMENT_KEY_DIR='.$this->keys);
        try {
            return parent::createApplication();
        } finally {
            putenv($previous === false ? 'MESSENGER_ENTITLEMENT_KEY_DIR' : 'MESSENGER_ENTITLEMENT_KEY_DIR='.$previous);
        }
    }

    public function testChannelMembershipAloneDoesNotCrossTheSelectedCompany(): void
    {
        $db = $this->runtimeConnection();
        $binding = $db->selectOne(<<<'SQL'
            SELECT account_id, resource_ref, incarnation, recovery_generation
            FROM public.tenant_binding WHERE singleton AND owner_id = 'tenant-postgres' AND plane_kind = 'tenant_data'
            SQL);
        self::assertSame('account:'.$binding->account_id, $binding->resource_ref);
        $this->app['config']->set('runtime.tenant_binding', (array) $binding);
        $this->enableFeature($binding->account_id);
        $access = static fn (
            string $company,
            string $role,
            string $actor = self::ACTOR,
            ?string $generation = null,
        ): MessengerAccess => new MessengerAccess(
            new ScopeContext('flexcrm', $binding->account_id, $binding->incarnation, $company, ScopeMode::Scoped,
                [$company], $actor, $role, SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
                scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                    $binding->resource_ref, $binding->incarnation, $generation ?? $binding->recovery_generation,
                )), false, ['comms.messenger.enabled', 'comms.channel.create'],
        );
        $first = $access(self::COMPANY, self::ROLE);
        $second = $access(UuidV7::generate(), UuidV7::generate());
        $after = UuidV7::generate();
        $create = function (MessengerAccess $principal): string {
            $title = 'channel-'.bin2hex(random_bytes(6));
            $channel = $this->requestAs($principal, self::CHANNELS, ['type' => 'team_private', 'title' => $title])
                ->assertCreated()->assertJsonPath('data.title', $title)->assertJsonPath('data.company_id', $principal->companyId);

            return $channel->json('data.id');
        };
        $own = $create($first);
        $other = $create($second);
        $command = ['client_message_id' => UuidV7::generate(), 'body' => 'body-'.bin2hex(random_bytes(6))];
        $this->requestAs($first, self::CHANNELS.'/'.$own.'/messages', $command)
            ->assertCreated()->assertJsonPath('data.body', $command['body'])->assertJsonPath('data.sender_id', self::ACTOR);
        $this->requestAs($second, self::CHANNELS.'/'.$own.'/messages', $command)
            ->assertForbidden()->assertJsonPath('error_code', 'messenger.channel_access_denied')->assertDontSee($command['body']);
        $this->requestAs($first, self::CHANNELS.'/'.$own.'/messages')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.body', $command['body']);

        $this->getJson(self::CHANNELS, ['FlexCrm-Company-Id' => self::COMPANY, 'FlexCrm-Active-Role' => self::ROLE])
            ->assertForbidden()->assertJsonPath('error_code', 'tenant_context_denied');
        foreach ([[$first, $own, $other], [$second, $other, $own], [$first, $own, $other]] as [$principal, $visible, $hidden]) {
            $list = $this->requestAs($principal, self::CHANNELS.'?after='.$after)->assertOk()->assertDontSee($hidden);
            self::assertSame([$visible], array_column($list->json('data'), 'id'));
            self::assertSame($principal->companyId, $list->json('data.0.company_id'));
            $this->requestAs($principal, self::CHANNELS.'/'.$hidden.'/messages')
                ->assertForbidden()->assertJsonPath('error_code', 'messenger.channel_access_denied')->assertJsonMissingPath('data');
        }
        $this->requestAs($access(self::COMPANY, self::ROLE, generation: 'stale'), self::CHANNELS)
            ->assertStatus(503)->assertJsonPath('error_code', 'tenant_binding_unavailable')->assertJsonMissingPath('data');
        $newRole = $access(self::COMPANY, UuidV7::generate());
        $this->requestAs(new MessengerAccess($newRole->scope, false, []), self::CHANNELS.'/'.$own.'/messages')
            ->assertForbidden()->assertJsonPath('error_code', 'messenger.access_denied')->assertDontSee($command['body']);
        $this->requestAs($access(self::COMPANY, self::ROLE, UuidV7::generate()), self::CHANNELS)
            ->assertOk()->assertJsonPath('data', []);
    }

    // The host supplies MessengerAccess. Test this boundary against the registered routes and the real tariff gate.
    private function requestAs(MessengerAccess $principal, string $path, ?array $payload = null): TestResponse
    {
        $request = Request::create($path, $payload === null ? 'GET' : 'POST',
            server: [
                'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
                'HTTP_FLEXCRM_COMPANY_ID' => self::COMPANY, 'HTTP_FLEXCRM_ACTIVE_ROLE' => self::ROLE,
            ],
            content: $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $request->attributes->set(MessengerAccess::class, $principal);
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);

        return TestResponse::fromBaseResponse($response);
    }

    private function enableFeature(string $account): void
    {
        $config = $this->app['config'];
        TestGuardConfig::forPrefix('flexcrm')->assertEnvironmentAndHost($config->get('database.redis.central.host'));
        $config->set('database.redis.central.prefix', basename($this->keys).':');
        $pair = sodium_crypto_sign_keypair();
        mkdir($this->keys, 0700);
        file_put_contents($this->keys.'/keys.json', json_encode(['keys' => ['workspace' => [
            'status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ]]], JSON_THROW_ON_ERROR));
        $now = time();
        $jcs = new JcsCanonicalizer();
        $snapshot = [
            'schema_version' => 1, 'account_id' => $account, 'policy_epoch' => 3,
            'key_id' => 'workspace', 'signing_alg' => 'Ed25519',
            'features' => ['comms.messenger.enabled' => true], 'limits' => (object) [],
            'issued_at' => date(DATE_ATOM, $now), 'expires_at' => date(DATE_ATOM, $now + 300),
        ];
        $snapshot['signature_ed25519'] = base64_encode(sodium_crypto_sign_detached(
            'flexcrm:entitlement_snapshot:v1:'.$jcs->canonicalizeValue($snapshot), sodium_crypto_sign_secretkey($pair),
        ));
        sodium_memzero($pair);
        $redis = $this->app->make('redis')->connection('central');
        $redis->setex('ent:snap:v1:'.$account, 300, $jcs->canonicalizeValue($snapshot));
        $redis->setex('ent:epoch:v1:'.$account, 300, '3');
    }

    protected function tearDown(): void
    {
        if (is_file($this->keys.'/keys.json')) {
            unlink($this->keys.'/keys.json');
            rmdir($this->keys);
        }
        parent::tearDown();
    }
}
