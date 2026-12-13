<?php

declare(strict_types=1);

namespace FlexCrm\Tests\AiGateway;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Http\CellBootstrap;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\ExternalEgress\Contracts\WebhookEgress;
use FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma\WebhookProxymaWireEndpoint;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as LaravelKernel;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\RedisManager;
use PHPUnit\Framework\TestCase;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;
use Tenant\Laravel\Http\ContextRequestBoundary;

final class AiHttpKernelTenantBoundaryTest extends TestCase
{
    private ?Container $previousContainer = null;
    private string $keyDirectory;
    private string $accountId;
    private string $incarnation;
    private string $resourceRef;
    private string $recoveryGeneration;
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->keyDirectory = sys_get_temp_dir().'/ai-kernel-boundary-'.bin2hex(random_bytes(6));
        mkdir($this->keyDirectory, 0700);
        foreach (['feed', 'crm', 'ai', 'webhook-receipts'] as $cell) {
            file_put_contents($this->keyDirectory.'/'.$cell.'.json', json_encode([
                'active' => 'k1',
                'keys' => ['k1' => base64_encode(random_bytes(32))],
            ], JSON_THROW_ON_ERROR));
        }

        $this->accountId = UuidV7::generate();
        $this->incarnation = UuidV7::generate();
        $this->resourceRef = 'account:'.$this->accountId;
        $this->recoveryGeneration = '1';

        foreach (['APP_ENV', 'CHASSIS_UNIT_TEST', 'DB_USERNAME', 'FLEXCRM_TEST_RUN_ID', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS'] as $var) {
            $this->savedEnv[$var] = getenv($var);
        }
        putenv('APP_ENV=testing');
        putenv('CHASSIS_UNIT_TEST=0');
        putenv('DB_USERNAME=ai_gateway_runtime');
        putenv('FLEXCRM_TEST_RUN_ID=a1b2c3d4');
        putenv('FLEXCRM_TEST_ALLOWED_DB_HOSTS=127.0.0.1,localhost');
    }

    protected function tearDown(): void
    {
        \Illuminate\Foundation\Bootstrap\HandleExceptions::flushState($this);
        foreach ($this->savedEnv as $var => $value) {
            putenv($value === false ? $var : $var.'='.$value);
        }
        foreach (glob($this->keyDirectory.'/*.json') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->keyDirectory);
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
        }
        parent::tearDown();
    }

    public function testHttpKernelBootsBindsContextBoundaryEnforcesTenantAndCleansUpAcrossRequests(): void
    {
        $app = $this->bootAiApp();
        /** @var LaravelKernel $kernel */
        $kernel = $app->make(HttpKernelContract::class);
        $kernel->bootstrap();

        self::assertTrue($app->bound(ContextRequestBoundary::class));
        self::assertTrue($app->bound(TenantRuntime::class));
        self::assertTrue($kernel->hasMiddleware(CellBootstrap::class));
        self::assertTrue($kernel->hasMiddleware(CellHttpTenantAdmission::class));
        self::assertTrue($kernel->hasMiddleware(ContextRequestBoundaryMiddleware::class));

        $runtime = $app->make(TenantRuntime::class);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // 1. Health endpoint passes through without activating tenant frame.
        $up = $kernel->handle(Request::create('/up', 'GET'));
        self::assertSame(200, $up->getStatusCode());
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // 2. Positive signed Wire request activates verified tenant frame and resets afterwards.
        $observedStates = [];
        $egress = $this->createMock(WebhookEgress::class);
        $egress->expects(self::exactly(2))->method('deliver')->willReturnCallback(
            function () use ($runtime, &$observedStates): array {
                $state = $runtime->current();
                $observedStates[] = [
                    'kind' => $state->kind,
                    'account' => $state->context?->identity->id,
                    'incarnation' => $state->context?->binding->incarnation,
                    'resource_ref' => $state->context?->binding->resourceRef,
                ];

                return [
                    'delivery_id' => UuidV7::generate(),
                    'http_status' => 204,
                    'pinned_ip' => '93.184.215.14',
                    'receipt_sha256' => str_repeat('a', 64),
                    'replayed' => false,
                ];
            },
        );
        $app->instance(WebhookEgress::class, $egress);

        $redisConn = $this->createStub(PhpRedisConnection::class);
        $redisConn->method('set')->willReturn(true);
        $redis = $this->createStub(RedisManager::class);
        $redis->method('connection')->willReturn($redisConn);
        $app->instance(RedisManager::class, $redis);

        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $app->instance(DatabaseManager::class, $db);

        $sender = $this->feedSender();
        $firstReq = $this->signedWebhookRequest($sender, $this->accountId, $this->incarnation);
        $firstHttp = $kernel->handle($firstReq['http']);
        $firstReceipt = $sender->verifyResponse($firstReq['wire'], 'ai', new WireResponse(
            $firstHttp->getStatusCode(),
            $firstHttp->headers->all(),
            (string) $firstHttp->getContent(),
        ));
        self::assertSame(200, $firstReceipt->result->status);
        self::assertSame(WireOutcome::Applied, $firstReceipt->result->outcome);
        self::assertCount(1, $observedStates);
        self::assertSame(ContextKind::Active, $observedStates[0]['kind']);
        self::assertSame($this->accountId, $observedStates[0]['account']);
        self::assertSame($this->incarnation, $observedStates[0]['incarnation']);
        self::assertSame($this->resourceRef, $observedStates[0]['resource_ref']);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // 3. Wrong account is refused with signed 403 BEFORE entering tenant frame or controller.
        $wrongAccount = UuidV7::generate();
        $wrongReq = $this->signedWebhookRequest($sender, $wrongAccount, $this->incarnation);
        $wrongHttp = $kernel->handle($wrongReq['http']);
        $wrongReceipt = $sender->verifyResponse($wrongReq['wire'], 'ai', new WireResponse(
            $wrongHttp->getStatusCode(),
            $wrongHttp->headers->all(),
            (string) $wrongHttp->getContent(),
        ));
        self::assertSame(403, $wrongReceipt->result->status);
        self::assertSame('forbidden_issuer', $wrongReceipt->result->problem?->error_code);
        self::assertCount(1, $observedStates);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // 4. Unauthenticated non-Wire request fails closed with 403 tenant_context_denied.
        $unauth = $kernel->handle(Request::create('/v1/runs', 'POST'));
        self::assertSame(403, $unauth->getStatusCode());
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // 5. Subsequent valid request still succeeds cleanly with no leaked context.
        $thirdReq = $this->signedWebhookRequest($sender, $this->accountId, $this->incarnation);
        $thirdHttp = $kernel->handle($thirdReq['http']);
        $thirdReceipt = $sender->verifyResponse($thirdReq['wire'], 'ai', new WireResponse(
            $thirdHttp->getStatusCode(),
            $thirdHttp->headers->all(),
            (string) $thirdHttp->getContent(),
        ));
        self::assertSame(200, $thirdReceipt->result->status);
        self::assertCount(2, $observedStates);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    private function bootAiApp(): Application
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->booted(function (Application $booted): void {
            $prefix = 'proxyma.policy.project_defaults.';
            $booted->make('config')->set([
                $prefix.'tenant_account_id' => $this->accountId,
                $prefix.'tenant_incarnation' => $this->incarnation,
                $prefix.'tenant_resource_ref' => $this->resourceRef,
                $prefix.'tenant_recovery_generation' => $this->recoveryGeneration,
                $prefix.'wire_key_directory' => $this->keyDirectory,
                $prefix.'receipt_key_directory' => $this->keyDirectory,
            ]);
        });

        return $app;
    }

    private function feedSender(): WireProtocol
    {
        return new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm',
                'feed',
                ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
                'central',
                signatureSuffix: 'Context-Sig',
                scopeIdClaim: 'company_id',
                scopeModeClaim: 'company_mode',
            ),
            new MountedWireKeys(new FileSecrets($this->keyDirectory)),
        );
    }

    /**
     * @return array{wire: \FlexChassis\Wire\WireRequest, http: Request}
     */
    private function signedWebhookRequest(WireProtocol $sender, string $accountId, string $incarnation): array
    {
        $companyId = UuidV7::generate();
        $trace = '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01';
        $context = WireContext::fromClaims([
            'account_id' => $accountId,
            'incarnation' => $incarnation,
            'company_id' => $companyId,
            'company_mode' => 'scoped',
            'actor_id' => UuidV7::generate(),
            'active_role_id' => UuidV7::generate(),
            'active_role_slug' => 'company_owner',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issuer_cell' => 'feed',
            'audience_cell' => 'ai',
            'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $sender->headers);

        $timestamp = (string) time();
        $payload = [
            'subscription_id' => UuidV7::generate(),
            'target_url' => 'https://webhook.example.test/receive',
            'body_base64' => base64_encode('{}'),
            'headers' => [
                'FlexCrm-Delivery-Id' => UuidV7::generate(),
                'FlexCrm-Webhook-Timestamp' => $timestamp,
                'FlexCrm-Signature' => 't='.$timestamp.',v1='.str_repeat('a', 64),
                'FlexCrm-Event-Type' => 'test.event',
                'FlexCrm-Event-Id' => UuidV7::generate(),
                'traceparent' => $trace,
            ],
        ];
        $wire = $sender->request(
            new WireOperation(WebhookProxymaWireEndpoint::OPERATION, 'POST', WebhookProxymaWireEndpoint::PATH),
            $context,
            UuidV7::generate(),
            UuidV7::generate(),
            json_encode($payload, JSON_THROW_ON_ERROR),
            10_000,
            $trace,
        );
        $http = Request::create($wire->path, $wire->method, content: $wire->body);
        $http->headers->add($wire->headers);

        return ['wire' => $wire, 'http' => $http];
    }
}
