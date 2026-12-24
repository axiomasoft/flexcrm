<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Http\CellBootstrap;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\DocumentTemplates\Presentation\Wire\RenderSnapshotWireHandler;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as LaravelKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use LogicException;
use PHPUnit\Framework\TestCase;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;
use Tenant\Laravel\Http\ContextRequestBoundary;

final class FilesHttpKernelTenantBoundaryTest extends TestCase
{
    private ?Container $previousContainer = null;
    private string $keyDirectory = '';
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->keyDirectory = sys_get_temp_dir().'/files-kernel-boundary-'.bin2hex(random_bytes(6));
        mkdir($this->keyDirectory, 0700);
        foreach (['crm', 'files'] as $cell) {
            file_put_contents($this->keyDirectory.'/'.$cell.'.json', json_encode([
                'active' => 'k1',
                'keys' => ['k1' => base64_encode(random_bytes(32))],
            ], JSON_THROW_ON_ERROR));
        }
        foreach ([
            'APP_ENV', 'CHASSIS_UNIT_TEST', 'DB_USERNAME', 'FLEXCRM_TEST_RUN_ID', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS',
            'FILES_WIRE_KEY_DIR',
        ] as $var) {
            $this->savedEnv[$var] = getenv($var);
        }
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
        if (is_dir($this->keyDirectory)) {
            rmdir($this->keyDirectory);
        }
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
        }
        parent::tearDown();
    }

    public function testHttpKernelRejectsMissingProofAndActivatesOnlyTheDeployedTenant(): void
    {
        $accountId = UuidV7::generate();
        $incarnation = UuidV7::generate();
        $resourceRef = 'account:'.$accountId;
        $recoveryGen = '1';
        $app = $this->boot($accountId, $incarnation, $resourceRef, $recoveryGen);
        /** @var LaravelKernel $kernel */
        $kernel = $app->make(HttpKernelContract::class);
        $kernel->bootstrap();

        self::assertTrue($app->bound(ContextRequestBoundary::class));
        self::assertTrue($app->bound(TenantRuntime::class));
        self::assertTrue($kernel->hasMiddleware(CellBootstrap::class));
        self::assertTrue($kernel->hasMiddleware(CellHttpTenantAdmission::class));
        self::assertTrue($kernel->hasMiddleware(ContextRequestBoundaryMiddleware::class));

        $runtime = $app->make(TenantRuntime::class);
        $calls = 0;
        $app->make(Router::class)->get('/api/v1/files/_boundary_probe', static function () use ($runtime, &$calls): JsonResponse {
            $calls++;
            $state = $runtime->current();

            return new JsonResponse([
                'kind' => $state->kind,
                'account' => $state->context?->identity->id,
                'incarnation' => $state->context?->binding->incarnation,
            ], 200);
        });

        self::assertSame(200, $kernel->handle(Request::create('/up', 'GET'))->getStatusCode());
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        $okReq = Request::create('/api/v1/files/_boundary_probe', 'GET');
        $okReq->attributes->set(ScopeContext::class, $this->scope($accountId, $incarnation, $resourceRef, $recoveryGen));
        $okRes = $kernel->handle($okReq);
        self::assertSame(200, $okRes->getStatusCode());
        self::assertSame([
            'kind' => 'active',
            'account' => $accountId,
            'incarnation' => $incarnation,
        ], json_decode((string) $okRes->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(1, $calls);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        self::assertNull($okReq->attributes->get(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));

        foreach ([null, '2'] as $generation) {
            $incomplete = Request::create('/api/v1/files/_boundary_probe', 'GET');
            $incomplete->attributes->set(ScopeContext::class, $this->scope($accountId, $incarnation, $resourceRef, $generation));
            self::assertSame($generation === null ? 403 : 503, $kernel->handle($incomplete)->getStatusCode());
            self::assertSame(1, $calls);
            self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        }

        $wrong = Request::create('/api/v1/files/_boundary_probe', 'GET');
        $wrongAccount = UuidV7::generate();
        $wrong->attributes->set(ScopeContext::class, $this->scope($wrongAccount, $incarnation, 'account:'.$wrongAccount, $recoveryGen));
        $wrongRes = $kernel->handle($wrong);
        self::assertSame(403, $wrongRes->getStatusCode());
        self::assertSame('tenant_context_denied', $this->errorCode($wrongRes));
        self::assertSame(1, $calls);

        $system = Request::create('/api/v1/files/_boundary_probe', 'GET');
        $system->attributes->set(ScopeContext::class, $this->scope($accountId, $incarnation, $resourceRef, $recoveryGen, ScopeMode::System));
        self::assertSame(403, $kernel->handle($system)->getStatusCode());
        self::assertSame(1, $calls);

        $unauth = $kernel->handle(Request::create('/api/v1/files/_boundary_probe', 'GET'));
        self::assertSame(403, $unauth->getStatusCode());
        self::assertSame('tenant_context_denied', $this->errorCode($unauth));
        self::assertSame(1, $calls);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        $next = Request::create('/api/v1/files/_boundary_probe', 'GET');
        $next->attributes->set(ScopeContext::class, $this->scope($accountId, $incarnation, $resourceRef, $recoveryGen));
        self::assertSame(200, $kernel->handle($next)->getStatusCode());
        self::assertSame(2, $calls);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    public function testSignedWireMatchesTheDeployedTenantAndUnsignedWireDoesNotReachTheRoute(): void
    {
        $accountId = UuidV7::generate();
        $incarnation = UuidV7::generate();
        $resourceRef = 'account:'.$accountId;
        $app = $this->boot($accountId, $incarnation, $resourceRef, '1');
        /** @var LaravelKernel $kernel */
        $kernel = $app->make(HttpKernelContract::class);
        $kernel->bootstrap();

        $sender = new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm',
                'crm',
                ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
                'central',
                signatureSuffix: 'Context-Sig',
                scopeIdClaim: 'company_id',
                scopeModeClaim: 'company_mode',
            ),
            new MountedWireKeys(new FileSecrets($this->keyDirectory)),
        );
        $path = '/internal/v1/files/nodes/get-meta-batch';
        $operation = new WireOperation('files.nodes.get_meta_batch', 'POST', $path, mutation: false);

        $unsigned = Request::create($path, 'POST', content: '{}');
        $unsignedRes = $kernel->handle($unsigned);
        self::assertSame(401, $unsignedRes->getStatusCode());
        self::assertSame(ContextKind::Missing, $app->make(TenantRuntime::class)->current()->kind);

        $wrong = $this->signed($sender, $operation, UuidV7::generate(), $incarnation);
        $wrongHttp = $kernel->handle($wrong['http']);
        $wrongReceipt = $sender->verifyResponse($wrong['wire'], 'files', new WireResponse(
            $wrongHttp->getStatusCode(),
            $wrongHttp->headers->all(),
            (string) $wrongHttp->getContent(),
        ));
        self::assertSame(403, $wrongReceipt->result->status);
        self::assertSame('forbidden_issuer', $wrongReceipt->result->problem?->error_code);

        $ok = $this->signed($sender, $operation, $accountId, $incarnation);
        $okHttp = $kernel->handle($ok['http']);
        self::assertNotSame(401, $okHttp->getStatusCode());
        self::assertNotSame('forbidden_issuer', $this->errorCode($okHttp));
        self::assertSame(ContextKind::Missing, $app->make(TenantRuntime::class)->current()->kind);
    }

    public function testCompanyClaimPassesAdmissionAndTheRenderWireKernel(): void
    {
        $accountId = UuidV7::generate();
        $incarnation = UuidV7::generate();
        $resourceRef = 'account:'.$accountId;
        $app = $this->boot($accountId, $incarnation, $resourceRef, '1');
        $app->bind(AuthorizerInterface::class, static fn (): AuthorizerInterface => new class implements AuthorizerInterface {
            public function authorize(WireCall $call, ScopeContext $scope): AuthzSnapshot
            {
                throw new LogicException('The render kernel must refuse a missing company scope before authorization.');
            }
        });
        $app->bind(EpochFenceReaderInterface::class, static fn (): EpochFenceReaderInterface => new class implements EpochFenceReaderInterface {
            public function assertCurrent(ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot): void {}
        });
        /** @var LaravelKernel $kernel */
        $kernel = $app->make(HttpKernelContract::class);
        $kernel->bootstrap();

        $connection = $this->createStub(Connection::class);
        $connection->method('transactionLevel')->willReturn(0);
        $databases = $this->createStub(DatabaseManager::class);
        $databases->method('connection')->willReturn($connection);
        $app->instance(RenderSnapshotWireHandler::class, new RenderSnapshotWireHandler($app, $databases));

        $sender = new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm',
                'crm',
                ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
                'central',
                signatureSuffix: 'Context-Sig',
                scopeIdClaim: 'company_id',
                scopeModeClaim: 'company_mode',
            ),
            new MountedWireKeys(new FileSecrets($this->keyDirectory)),
        );
        $operation = new WireOperation(RenderSnapshotWireHandler::OPERATION, 'POST', RenderSnapshotWireHandler::PATH);
        $signed = $this->signed($sender, $operation, $accountId, $incarnation);
        $response = $kernel->handle($signed['http']);
        $body = (string) $response->getContent();
        $receipt = $sender->verifyResponse($signed['wire'], 'files', new WireResponse(
            $response->getStatusCode(),
            $response->headers->all(),
            $body,
        ));

        self::assertSame(403, $response->getStatusCode(), $body);
        self::assertSame('invalid_tenant_binding', $receipt->result->problem?->error_code, $body);
        self::assertSame(ContextKind::Missing, $app->make(TenantRuntime::class)->current()->kind);
    }

    private function boot(string $accountId, string $incarnation, string $resourceRef, string $recoveryGen): Application
    {
        putenv('APP_ENV=testing');
        putenv('CHASSIS_UNIT_TEST=0');
        putenv('DB_USERNAME=office_files_runtime');
        putenv('FLEXCRM_TEST_RUN_ID=f11e5001');
        putenv('FLEXCRM_TEST_ALLOWED_DB_HOSTS=127.0.0.1,localhost');
        putenv('FILES_WIRE_KEY_DIR='.$this->keyDirectory);

        /** @var Application $app */
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->booted(function (Application $booted) use ($accountId, $incarnation, $resourceRef, $recoveryGen): void {
            $booted->make('config')->set('runtime.tenant_binding', [
                'account_id' => $accountId,
                'incarnation' => $incarnation,
                'resource_ref' => $resourceRef,
                'recovery_generation' => $recoveryGen,
            ]);
            $booted->make('config')->set('files.wire_key_directory', $this->keyDirectory);
        });

        return $app;
    }

    private function scope(
        string $accountId,
        string $incarnation,
        string $resourceRef,
        ?string $recoveryGen,
        ScopeMode $mode = ScopeMode::Scoped,
    ): ScopeContext {
        $companyId = UuidV7::generate();

        return new ScopeContext(
            'flexcrm',
            $accountId,
            $incarnation,
            $mode === ScopeMode::System ? null : $companyId,
            $mode,
            $mode === ScopeMode::System ? [] : [$companyId],
            UuidV7::generate(),
            UuidV7::generate(),
            SchemaSearchPath::from(['files', 'ext', 'pg_temp']),
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($resourceRef, $incarnation, $recoveryGen),
        );
    }

    /**
     * @return array{wire: \FlexChassis\Wire\WireRequest, http: Request}
     */
    private function signed(WireProtocol $sender, WireOperation $operation, string $accountId, string $incarnation): array
    {
        $trace = '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01';
        $context = WireContext::fromClaims([
            'account_id' => $accountId,
            'incarnation' => $incarnation,
            'company_id' => UuidV7::generate(),
            'company_mode' => 'scoped',
            'actor_id' => UuidV7::generate(),
            'active_role_id' => UuidV7::generate(),
            'active_role_slug' => 'files_user',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issuer_cell' => 'crm',
            'audience_cell' => 'files',
            'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $sender->headers);
        $wire = $sender->request(
            $operation,
            $context,
            UuidV7::generate(),
            $operation->mutation ? UuidV7::generate() : null,
            '{"node_ids":["'.UuidV7::generate().'"]}',
            10_000,
            $trace,
        );
        $http = Request::create($wire->path, $wire->method, content: $wire->body);
        $http->headers->add($wire->headers);

        return ['wire' => $wire, 'http' => $http];
    }

    private function errorCode(\Symfony\Component\HttpFoundation\Response $response): ?string
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? ($decoded['error_code'] ?? null) : null;
    }
}
