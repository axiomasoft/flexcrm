<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Tenancy;

use App\Tenancy\OrgScopeExtensionDecoder;
use App\Tenancy\OrgScopeFacility;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use FlexChassis\Runtime\Tenancy\TenantBindingAdapter;
use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PDO;
use Pdo\Pgsql;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Enums\ContextKind;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextRestoreFailed;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;

/** Shared P2.5 fixtures for the framework and the real PostgreSQL contract. */
abstract class RuntimeTestCase extends TestCase
{
    protected const string ACCOUNT = '0194f3a0-0002-7000-8000-000000000003';
    protected const string INCARNATION = '0194f3a0-0003-7000-8000-000000000004';
    protected const string ACTOR = '0194f3a0-0004-7000-8000-000000000005';
    protected const string COMPANY = '0194f3a0-0005-7000-8000-000000000006';
    protected const string ROLE = '0194f3a0-0006-7000-8000-000000000007';
    protected const string GENERATION = '00112233445566778899aabbccddeeff';
    protected const string RESOURCE = 'pg:trusted-resource';

    protected string $accountId = self::ACCOUNT;

    protected function bootRuntime(
        \Closure $connect,
        string $role = 'crm_core_runtime',
        array $routeOverrides = [],
        string $password = 'fixture-secret',
    ): Application {
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        [$signed, $key] = $this->signedRoute($routeOverrides);
        $app->booting(function (Application $app) use ($connect, $key, $role, $password): void {
            $app->instance(TenantBindingAdapter::class, new TenantBindingAdapter(['test' => $key], $connect));
            $app['config']->set([
                'cache.stores.central' => ['driver' => 'array'],
                'database.connections.pgsql.username' => $role,
                'database.connections.tenant_http.password' => $password,
                'database.connections.tenant_queue.password' => $password,
                'database.connections.tenant_http.sslmode' => 'prefer',
            ]);
            $this->configureRuntime($app);
        });
        try {
            $app->make(ConsoleKernel::class)->bootstrap();
        } finally {
            HandleExceptions::flushState($this);
        }
        $app['cache']->store('central')->put('tenant-route:v1:'.$this->accountId, [
            'state' => 'active',
            'resource_ref' => $signed['resource_ref'],
            'incarnation' => $signed['incarnation'],
            'route_revision' => $signed['route_revision'],
            'recovery_generation' => $signed['recovery_generation'],
            'signed_route' => $signed,
        ]);

        return $app;
    }

    protected function configureRuntime(Application $app): void {}

    /** @param array<string, string> $overrides */
    protected function scopeRef(array $overrides = []): ExtensionRef
    {
        return new ExtensionRef(OrgScopeExtensionDecoder::TYPE, 1, true, array_replace([
            'companyId' => self::COMPANY,
            'companyMode' => 'scoped',
            'activeRoleId' => self::ROLE,
            'activeRoleSlug' => 'auditor',
            'orgEpoch' => '1',
            'actorId' => self::ACTOR,
        ], $overrides));
    }

    protected function selection(?ExtensionRef $scope = null, ?BindingExpectation $binding = null): Selection
    {
        return Selection::tenant(new IsolationIdentity('account', $this->accountId), new ProfileRef('laravel-pg-database', 1),
            [$scope ?? $this->scopeRef()], $binding ?? new BindingExpectation(self::RESOURCE, self::INCARNATION, '1'));
    }

    /** @param array<string, mixed> $overrides
     *  @return array{array<string, mixed>, string}
     */
    protected function signedRoute(array $overrides = []): array
    {
        $data = array_replace([
            'cluster_id' => 'cell-1', 'database' => 'acc_fixture', 'host' => '127.0.0.1', 'port' => 6432,
            'incarnation' => self::INCARNATION, 'key_id' => 'test', 'recovery_generation' => self::GENERATION,
            'resource_ref' => self::RESOURCE, 'route_revision' => '1', 'expires_at' => time() + 300,
        ], $overrides);
        $key = sodium_crypto_sign_keypair();
        ksort($data, SORT_STRING);
        $message = "tenant-route-descriptor/v1\0".json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $data['signature'] = $encode(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($key)));

        return [$data, $encode(sodium_crypto_sign_publickey($key))];
    }

    /** @param array<string, mixed> $signed */
    protected function bindingInput(TenantBindingAdapter $adapter, array $signed): BindingVerificationInput
    {
        return new BindingVerificationInput($this->selection()->expectedBinding, $adapter->fromRoute([
            'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 6432, 'database' => 'acc_fixture',
            'username' => 'crm_core_runtime', 'password' => 'fixture-secret',
            'options' => [Pgsql::ATTR_DISABLE_PREPARES => true, PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false],
        ], ['signed_route' => $signed, 'recovery_generation' => self::GENERATION]));
    }

    /** @return array{PDO, string, string, int, string} */
    protected function postgresFixture(): array
    {
        $host = self::liveValue('DB_HOST');
        $hosts = explode(',', getenv('FLEXCRM_TEST_ALLOWED_DB_HOSTS') ?: '127.0.0.1,localhost');
        self::assertContains($host, $hosts);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9.-]+\z/', $host);
        $port = self::liveValue('DB_PORT');
        self::assertMatchesRegularExpression('/\A[0-9]{1,5}\z/', $port);
        $database = self::liveValue('DB_DATABASE');
        self::assertMatchesRegularExpression('/\Aacc_[a-z0-9_]+\z/', $database);
        self::assertSame('crm_core_runtime', self::liveValue('DB_USERNAME'));
        $password = self::liveValue('DB_PASSWORD');
        $pdo = new PDO(
            "pgsql:host=$host;port=$port;dbname=$database",
            'crm_core_runtime',
            $password,
            [Pgsql::ATTR_DISABLE_PREPARES => true, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        self::assertSame($database, $pdo->query('SELECT pg_catalog.current_database()')->fetchColumn());
        self::assertSame(19, intdiv((int) $pdo->query('SHOW server_version_num')->fetchColumn(), 10000));

        return [$pdo, $database, $host, (int) $port, $password];
    }

    protected static function liveValue(string $name): string
    {
        $value = getenv($name);
        self::assertIsString($value, 'Missing Phase 10 fixture value '.$name);
        self::assertNotSame('', $value);

        return $value;
    }

    /** @return array{QueueRegistry, string} */
    protected function signedRegistry(ConnectionHygiene $hygiene): array
    {
        $directory = sys_get_temp_dir().'/p25-queue-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        file_put_contents($directory.'/queue-hmac.json', json_encode([
            'active' => 'test', 'keys' => ['test' => base64_encode(random_bytes(32))],
        ], JSON_THROW_ON_ERROR));

        return [new QueueRegistry(new FileSecrets($directory), $hygiene), $directory];
    }

    protected function removeKeys(string $directory): void
    {
        unlink($directory.'/queue-hmac.json');
        rmdir($directory);
    }

    protected function markerPdo(
        string $database = 'acc_fixture',
        array|false $marker = ['recovery_generation' => self::GENERATION],
        string $role = 'crm_core_runtime',
    ): PDO {
        $identity = $this->createStub(PDOStatement::class);
        $identity->method('fetch')->willReturn([
            'database' => $database, 'login' => $role, 'role' => $role,
            'rolsuper' => false, 'rolbypassrls' => false, 'rolcanlogin' => true,
            'rolcreatedb' => false, 'rolcreaterole' => false, 'rolreplication' => false,
        ]);
        if ($marker !== false) {
            $marker['pg_now_sec'] = time();
        }
        $binding = $this->createMock(PDOStatement::class);
        $binding->method('execute')->with([self::RESOURCE, self::INCARNATION, 'acc_fixture', $role])->willReturn(true);
        $binding->method('fetch')->willReturnOnConsecutiveCalls($marker, false, $marker, false);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->willReturnMap([[PDO::ATTR_DRIVER_NAME, 'pgsql'], [PDO::ATTR_PERSISTENT, false]]);
        $pdo->method('query')->willReturn($identity);
        $pdo->method('prepare')->with(self::stringContains('public.tenant_binding'))->willReturn($binding);

        return $pdo;
    }
}

final class SafeTenantRuntimeL1L2Test extends RuntimeTestCase
{
    public function testColdHttpAdmitsSignedRouteWithZeroCentralSqlAndRestoresScope(): void
    {
        $connections = 0;
        $pdo = $this->markerPdo();
        $app = $this->bootRuntime(function (array $route) use (&$connections, $pdo): PDO {
            $connections++;
            self::assertSame('acc_fixture', $route['database']);

            return $pdo;
        });
        $central = $app->make(DatabaseManager::class)->connection('central');
        $central->setPdo(static fn () => self::fail('The central PDO must never open.'));
        $central->beforeExecuting(static fn () => self::fail('Central SQL during runtime admission.'));

        $runtime = $app->make(TenantRuntime::class);
        $app['router']->get('/_tenant_probe', static function () use ($app, $runtime): string {
            self::assertSame(self::ACCOUNT, $runtime->current()->context->identity->id);
            self::assertSame('auditor', $app->make(OrgScopeFacility::ACTIVE)->isolation->extensions[0]->refs['activeRoleSlug']);

            return 'tenant admitted';
        });
        $request = Request::create('/_tenant_probe');
        $request->attributes->set(Selection::class, $this->selection());
        $kernel = $app->make(Kernel::class);
        $response = $kernel->handle($request);
        ob_start();
        try {
            $response->send(false);
            self::assertSame('tenant admitted', ob_get_contents());
        } finally {
            ob_end_clean();
        }
        $kernel->terminate($request, $response);
        self::assertSame(1, $connections);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        self::assertFalse($app->bound(OrgScopeFacility::ACTIVE));
    }

    #[Group('postgres')]
    public function testColdHttpVerifiesTheMarkerOnTheAdmittedPostgresConnection(): void
    {
        [$fixture, $database, $host, $port, $password] = $this->postgresFixture();
        $marker = $fixture->query(
            'SELECT resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton',
        )->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($marker);
        $app = $this->bootRuntime(
            static fn (array $route): PDO => new PostgresConnector()->connect($route),
            routeOverrides: [...$marker, 'host' => $host, 'port' => $port, 'database' => $database],
            password: $password,
        );
        $manager = $app->make(DatabaseManager::class);
        $central = $manager->connection('central');
        $central->setPdo(static fn () => self::fail('The central PostgreSQL PDO was opened.'));
        $central->beforeExecuting(static fn () => self::fail('Central PostgreSQL executed SQL.'));
        $app['router']->get('/_pooled_probe', static function () use ($manager, $database): string {
            return (string) $manager->connection('tenant')->getPdo()->query('SELECT pg_catalog.current_database()')->fetchColumn();
        });
        $request = Request::create('/_pooled_probe');
        $request->attributes->set(Selection::class, $this->selection(binding: new BindingExpectation($marker['resource_ref'], $marker['incarnation'], '1')));
        ob_start();
        try {
            $app->handleRequest($request);
            self::assertSame($database, ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertSame(ContextKind::Missing, $app->make(TenantRuntime::class)->current()->kind);
    }

    /** @return iterable<string, array{string, class-string}> */
    public static function staleBindings(): iterable
    {
        yield 'incarnation' => ['incarnation', StaleIncarnation::class];
        yield 'revision' => ['route_revision', StaleRoute::class];
        yield 'generation' => ['recovery_generation', RecoveryGenerationFence::class];
        yield 'tampered signature' => ['signature', BindingMismatch::class];
        yield 'missing marker' => ['missing_marker', BindingMismatch::class];
        yield 'wrong database' => ['wrong_database', BindingMismatch::class];
        yield 'marker from old generation' => ['marker_generation', RecoveryGenerationFence::class];
    }

    #[DataProvider('staleBindings')]
    public function testRejectsStaleOrTamperedBindingBeforeEntering(string $field, string $exception): void
    {
        $claims = match ($field) {
            'incarnation' => ['incarnation' => self::COMPANY],
            'route_revision' => ['route_revision' => '2'],
            'recovery_generation' => ['recovery_generation' => str_repeat('a', 32)],
            default => [],
        };
        [$value, $key] = $this->signedRoute($claims);
        if ($field === 'signature') {
            $value['signature'] = str_repeat('a', 86);
        }
        $adapter = new TenantBindingAdapter(['test' => $key]);
        $pdo = match ($field) {
            'missing_marker' => $this->markerPdo(marker: false),
            'wrong_database' => $this->markerPdo(database: 'wrong_account_db'),
            'marker_generation' => $this->markerPdo(marker: ['recovery_generation' => str_repeat('a', 32)]),
            default => $this->createMock(PDO::class),
        };
        if ($claims !== [] || $field === 'signature') {
            $pdo->expects(self::never())->method('getAttribute');
        }
        $this->expectException($exception);
        $adapter->verifyConnection($this->bindingInput($adapter, $value), $pdo);
    }

    public function testMissingScopeIsDenied(): void
    {
        $decoder = new OrgScopeExtensionDecoder();
        $phase = $this->createStub(PhaseContext::class);
        $phase->method('candidate')->willReturn(ContextState::missing());
        $this->expectException(ContextDenied::class);
        $decoder->validate($this->scopeRef(), $phase, new Purpose('tenant:http'));
    }

    public function testTamperedScopeIsDeniedEvenWhenItsValuesHaveTheRightTypes(): void
    {
        $selection = $this->selection();
        $phase = $this->createStub(PhaseContext::class);
        $phase->method('candidate')->willReturn(ContextState::active(new IsolationContext(
            IsolationMode::Tenant, $selection->identity, $selection->expectedProfile, $selection->expectedBinding, $selection->extensions,
        )));
        $this->expectException(ContextDenied::class);
        new OrgScopeExtensionDecoder()->validate($this->scopeRef(['activeRoleSlug' => 'administrator']), $phase, new Purpose('tenant:http'));
    }

    public function testRequestBodyAndQueryCannotSupplyTheTenantScope(): void
    {
        $app = $this->bootRuntime(static fn () => self::fail('An untrusted request opened a PDO.'));
        $app['router']->post('/_untrusted', static fn () => self::fail('An untrusted request entered the application.'));
        $request = Request::create('/_untrusted?companyId='.self::COMPANY, 'POST', ['actorId' => self::ACTOR]);
        $response = $app->make(Kernel::class)->handle($request);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('tenant_context_denied', $problem['error_code']);
        self::assertSame(403, $problem['status']);
        self::assertSame(ContextKind::Missing, $app->make(TenantRuntime::class)->current()->kind);
    }

    public function testLeakedTransactionPoisonsTheRuntimeAndRemovesProductBinding(): void
    {
        $pdo = $this->markerPdo();
        $app = $this->bootRuntime(static fn () => $pdo);
        $runtime = $app->make(TenantRuntime::class);
        $app['config']->set([
            'database.connections.central.database' => 'central_fixture',
            'database.connections.central.username' => 'cp_runtime',
        ]);
        $connection = $app->make(DatabaseManager::class)->connection('central');
        $leaked = $this->markerPdo(database: 'central_fixture', role: 'cp_runtime');
        $leaked->expects(self::once())->method('beginTransaction')->willReturn(true);
        $connection->setPdo($leaked);
        try {
            $runtime->run($this->selection(), new Purpose('tenant:http'), static fn () => $connection->beginTransaction());
            self::fail('A leaked Laravel transaction escaped restore.');
        } catch (RuntimePoisoned $failure) {
            $restore = $failure->causes()[0];
            self::assertInstanceOf(ContextRestoreFailed::class, $restore);
            self::assertInstanceOf(RuntimePoisoned::class, $restore->causes()[0]);
        }
        self::assertFalse($app->bound(OrgScopeFacility::ACTIVE));
        $this->expectException(RuntimePoisoned::class);
        $runtime->run($this->selection(), new Purpose('tenant:http'), static fn () => self::fail('Poisoned runtime entered a new frame.'));
    }

    public function testOpaqueDomainReferenceIsSeparateFromHostUuid(): void
    {
        $bridge = new TenantRefBridge('account:opaque-reference', self::COMPANY);
        self::assertSame('account:opaque-reference', $bridge->toDomainTenantRef());
        self::assertSame(self::COMPANY, $bridge->toHostUuid());
        $this->expectException(InvalidArgumentException::class);
        new TenantRefBridge('account:opaque-reference', strtoupper(self::COMPANY));
    }
}
