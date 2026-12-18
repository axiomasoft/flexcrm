<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Testing\{ServiceComponentTestCase, TestGuardConfig};
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\{WireOperation, WireOutcome, WireProtocol, WireResponse, WireResult};
use FlexCrm\Modules\Messenger\Application\Actions\EnsureProjectSpaceAction;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\MessengerModuleManifest;
use FlexCrm\Modules\Messenger\Presentation\Wire\ApplyProjectFenceHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Symfony\Component\Process\Process;

trait ProjectWireFixture
{
    private string $keys;
    private MessengerAccess $owner;
    private array $body;
    private array $claims;

    public function createApplication(): Application
    {
        $this->keys = sys_get_temp_dir().'/messenger-owner-'.bin2hex(random_bytes(12));
        $previous = getenv('MESSENGER_ENTITLEMENT_KEY_DIR');
        putenv('MESSENGER_ENTITLEMENT_KEY_DIR='.$this->keys);
        try {
            return parent::createApplication();
        } finally {
            putenv($previous === false ? 'MESSENGER_ENTITLEMENT_KEY_DIR' : 'MESSENGER_ENTITLEMENT_KEY_DIR='.$previous);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->runtimeConnection();
        $row = $db->selectOne('SELECT * FROM public.tenant_binding WHERE singleton');
        self::assertSame('messenger_runtime', $db->scalar('SELECT session_user'));
        $scope = new ScopeContext(
            'flexcrm', $row->account_id, $row->incarnation, $company = UuidV7::generate(), ScopeMode::Scoped, [$company],
            UuidV7::generate(), UuidV7::generate(), SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
            activeRoleSlug: 'project_owner', scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($row->resource_ref, $row->incarnation, $row->recovery_generation),
        );
        $this->app['config']->set('runtime.tenant_binding', [
            'resource_ref' => $scope->binding->resourceRef, 'incarnation' => $scope->incarnation,
            'account_id' => $scope->accountId, 'recovery_generation' => $scope->binding->recoveryGeneration,
        ]);
        $this->app['config']->set('messenger.wire_key_directory', $this->keys);
        mkdir($this->keys, 0700);
        foreach (['crm', 'messenger', 'files'] as $cell) {
            file_put_contents($this->keys.'/'.$cell.'.json', json_encode([
                'active' => 'test', 'keys' => ['test' => base64_encode(random_bytes(32))],
            ], JSON_THROW_ON_ERROR));
        }
        $this->claims = [
            'account_id' => $scope->accountId, 'incarnation' => $scope->incarnation, 'company_id' => $scope->scopeId,
            'company_mode' => 'scoped', 'actor_id' => $scope->actorId, 'active_role_id' => $scope->activeRoleId,
            'active_role_slug' => $scope->activeRoleSlug, 'role_revision' => 2, 'policy_epoch' => 3,
            'access_epoch' => 4, 'org_epoch' => 5, 'issuer_cell' => 'crm', 'audience_cell' => 'messenger',
            'issued_at_unix_ms' => (int) (microtime(true) * 1000), 'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ];
        $this->owner = new MessengerAccess($scope, false,
            ['comms.messenger.enabled', 'messenger.channel.read', 'messenger.message.post_internal'],
            array_replace($this->claims, ['issuer_cell' => 'messenger', 'audience_cell' => 'crm']),
        );
        $this->body = ['projectId' => UuidV7::generate(), 'title' => 'Project '.UuidV7::generate(),
            'memberUserIds' => [$scope->actorId, UuidV7::generate()]];
        $this->enableMessenger($scope->accountId);
    }

    private function enableMessenger(string $account): void
    {
        $config = $this->app['config'];
        TestGuardConfig::forPrefix('flexcrm')->assertEnvironmentAndHost($config->get('database.redis.central.host'));
        $config->set('database.redis.central.prefix', basename($this->keys).':');
        $pair = sodium_crypto_sign_keypair();
        file_put_contents($this->keys.'/keys.json', json_encode(['keys' => ['test' => [
            'status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ]]], JSON_THROW_ON_ERROR));
        $now = time();
        $jcs = new JcsCanonicalizer();
        $snapshot = [
            'schema_version' => 1, 'account_id' => $account, 'policy_epoch' => 3, 'key_id' => 'test', 'signing_alg' => 'Ed25519',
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

    private function command(
        string $operation, array $body, string $path = EnsureProjectSpaceAction::PATH,
        array $claims = [], ?string $key = null,
    ): WireResult {
        $claims += $this->claims;
        $config = new WireHeaderConfig('FlexCrm', $claims['issuer_cell'], ['central', 'crm', 'files', 'messenger'],
            'central', 'Context-Sig', 'company_id', 'company_mode');
        $wire = new WireProtocol($config, new MountedWireKeys(new FileSecrets($this->keys)));
        $signed = $wire->request(new WireOperation(MessengerModuleManifest::PROJECT_WIRE_ROUTES[$path], 'POST', $path),
            WireContext::fromClaims($claims, $config), $operation, $key ?? $operation, json_encode($body, JSON_THROW_ON_ERROR),
            3000, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');
        $request = Request::create('https://localhost'.$path, 'POST', content: $signed->body);
        $request->headers->add($signed->headers);
        $kernel = $this->app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertFalse($request->attributes->has(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));
        $result = $wire->verifyResponse($signed, 'messenger', new WireResponse($response->getStatusCode(),
            $response->headers->all(), $response->getContent()))->result;
        self::assertNotSame(WireOutcome::Unknown, $result->outcome, 'Unsigned or unverifiable HTTP '.$response->getStatusCode());

        return $result;
    }

    /** A second kernel and PostgreSQL connection compete while the first owner holds a lock. */
    private function compete(string $operation, array $body, string $path = EnsureProjectSpaceAction::PATH): string
    {
        $process = new Process([PHP_BINARY, '-r', <<<'PHP'
            require 'tools/vendor/autoload.php';
            (new PHPUnit\TextUI\Configuration\Builder())->build(['phpunit', '--no-configuration']);
            require 'packages/testing/tests/integration-bootstrap.php';
            require $argv[1];
            echo (new FlexCrm\Tests\Messenger\ProjectWireAdmissionTest('peer'))->peer();
            PHP, __FILE__], dirname(__DIR__, 5));
        $process->setInput(json_encode([$this->keys, $operation, $this->claims, $body, $path,
            $this->app['config']->get('runtime.tenant_binding')], JSON_THROW_ON_ERROR));
        $process->setTimeout(8)->mustRun();

        return trim($process->getOutput());
    }

    public function peer(): int
    {
        [$this->keys, $operation, $this->claims, $body, $path, $binding] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        putenv('MESSENGER_ENTITLEMENT_KEY_DIR='.$this->keys);
        $this->app = require getenv('TEST_SERVICE_PATH').'/bootstrap/app.php';
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $this->app['config']->set('runtime.tenant_binding', $binding);
        $this->app['config']->set('messenger.wire_key_directory', $this->keys);
        $this->app['config']->set('database.redis.central.prefix', basename($this->keys).':');
        self::assertSame('messenger_runtime', $this->app['db']->connection('pgsql')->scalar('SELECT session_user'));

        return $this->command($operation, $body, $path)->status;
    }

    protected function tearDown(): void
    {
        if (isset($this->keys) && is_dir($this->keys)) {
            foreach (glob($this->keys.'/*.json') as $file) {
                unlink($file);
            }
            rmdir($this->keys);
        }
        parent::tearDown();
    }
}

final class ProjectWireAdmissionTest extends ServiceComponentTestCase
{
    use ProjectWireFixture;

    public function testTheKernelRequiresScopedCrmAndAnAdmittedMessengerAudience(): void
    {
        $selected = 0;
        $forgetSelection = false;
        $this->app['events']->listen(RouteMatched::class, static function (RouteMatched $match) use (&$selected, &$forgetSelection): void {
            self::assertTrue($match->request->attributes->has(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));
            if ($forgetSelection) {
                $match->request->attributes->remove(CellHttpTenantAdmission::SELECTION_ATTRIBUTE);
            }
            ++$selected;
        });
        $operation = UuidV7::generate();
        self::assertSame(403, $this->command($operation, $this->body, claims: ['audience_cell' => 'files'])->status);
        self::assertSame(0, $selected);
        self::assertSame(403, $this->command($operation, $this->body, claims: ['issuer_cell' => 'files'])->status);
        self::assertSame(0, $selected);
        $forgetSelection = true;
        self::assertSame(403, $this->command($operation, $this->body)->status);
        $forgetSelection = false;
        self::assertSame(403, $this->command($operation, $this->body, claims: ['role_revision' => 0])->status);
        self::assertSame(422, $this->command($operation, $this->body + ['actor_id' => UuidV7::generate()])->status);
        $result = $this->command($operation, $this->body);
        self::assertSame(200, $result->status, json_encode($result->problem, JSON_THROW_ON_ERROR));
        self::assertTrue($result->data->created);
        self::assertSame($this->body['projectId'], $result->data->projectId);
        self::assertSame('7', $result->data->channelId[14]);
        self::assertSame(409, $this->command($operation, $this->body, claims: ['company_id' => UuidV7::generate()])->status);
        self::assertSame(5, $selected);
        self::assertSame(404, $this->command(UuidV7::generate(), $this->body, claims: ['company_id' => UuidV7::generate()])->status);
        $member = $this->command(UuidV7::generate(), $this->body, claims: [
            'actor_id' => $this->body['memberUserIds'][1], 'active_role_id' => UuidV7::generate(),
        ]);
        self::assertFalse($member->data->created);
        self::assertSame($result->data->channelId, $member->data->channelId);
        self::assertSame(409, $this->command($operation, array_replace($this->body, ['title' => 'changed']))->status);
        $channel = $result->data->channelId;
        $fence = ['projectId' => $this->body['projectId'], 'resourceId' => $channel,
            'operationId' => $key = UuidV7::generate(), 'nextEpoch' => 8, 'decision' => 'archive'];
        $path = ApplyProjectFenceHandler::PATH;
        self::assertSame(422, $this->command($key, $fence, $path, key: UuidV7::generate())->status);
        self::assertSame(403, $this->command($key, $fence, $path, ['issuer_cell' => 'files'])->status);
        self::assertSame(403, $this->command($key, $fence, $path, ['audience_cell' => 'files'])->status);
        $forgetSelection = true;
        self::assertSame(403, $this->command($key, $fence, $path)->status);
        $forgetSelection = false;
        $this->app->make(MessengerTransaction::class)->run($this->owner->scope, static function ($db) use ($channel): void {
            self::assertFalse($db->table('messenger.channel_scopes')->where('chatom_channel_id', $channel)->value('is_frozen'));
        });
        $receipt = $this->command($key, $fence, $path);
        self::assertSame(200, $receipt->status);
        self::assertEquals(['operationId' => $key, 'appliedEpoch' => 8, 'projectId' => $this->body['projectId'],
            'resourceId' => $channel], (array) $receipt->data);
        self::assertTrue($this->command($key, $fence, $path)->replayed);
        self::assertSame(409, $this->command($key, array_replace($fence, ['decision' => 'restrict']), $path)->status);
        self::assertSame(409, $this->command($other = UuidV7::generate(), array_replace($fence, ['operationId' => $other]), $path)->status);
        self::assertTrue($this->command($operation, $this->body)->replayed);
    }
}
