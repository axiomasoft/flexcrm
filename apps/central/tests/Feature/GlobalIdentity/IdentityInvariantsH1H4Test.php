<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity;

use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Runtime\FileSecrets;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\Signing\WireHeaderConfig;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireProtocol;
use FlexCMS\Testing\GuardedPostgresProvisioner;
use FlexCMS\Testing\PostgresAdmin;
use FlexCMS\Testing\TestGuardConfig;
use FlexCMS\Testing\TestRunJournal;
use FlexCrm\Modules\Identity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\Identity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\Identity\Domain\Identifier;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Identity\Infrastructure\GlobalIdentityServiceProvider;
use FlexCrm\Modules\Identity\Infrastructure\IdentityService;
use FlexCrm\Modules\Identity\Infrastructure\InvitationService;
use FlexCrm\Modules\Identity\Infrastructure\MountedWireKeys;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__, 5).'/tools/testing/autoload-platform.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexCrm\Modules\Identity\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 5).'/modules/central/Identity/src/'
            .str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

final class IdentityInvariantsH1H4Test extends TestCase
{
    #[Group('identity-integration')]
    public function test_wire_pins_the_signed_company_while_reading_the_account_route(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $actor = $fixture->identity();
            $account = $fixture->account($actor, 'signed-company');
            $pinned = null;
            $fixture->db->beforeExecuting(static function (string $sql, array $bindings, Connection $db) use (&$pinned): void {
                if ($db->transactionLevel() > 0 && str_contains($sql, '"cp_control_routes"')) {
                    $pinned = $db->getPdo()->query("SELECT pg_catalog.current_setting('flexcrm.company_id', true)")->fetchColumn();
                }
            });
            $reply = $fixture->wire('list-tokens', $account, $actor, UuidV7::generate(), ['account_id' => $account['account']]);
            self::assertSame(200, $reply->getStatusCode());
            self::assertSame($account['company'], $pinned);
        });
    }

    #[Group('identity-integration')]
    public function test_email_collision_is_an_error_and_phone_is_non_unique(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $first = $fixture->identity('Email@Acme.RU', '+79999999999');
            $second = $fixture->identity('another@acme.ru', '+79999999999');
            self::assertNotSame($first, $second);
            self::assertTrue(Identifier::valid($first));
            self::assertTrue(Identifier::valid($second));
            self::assertSame(2, $fixture->db->table('identity.cp_identities')->where('phone', '+79999999999')->count());
            try {
                $fixture->identity('email@acme.ru', '+79999999999');
                self::fail('The active normalized email must be unique.');
            } catch (DomainProblem $error) {
                self::assertSame(409, $error->httpStatus());
                self::assertSame('identity.email_exists', $error->errorCode);
            }
            $fixture->db->table('identity.cp_identities')->where('id', $first)->update(['deleted_at' => now()]);
            self::assertNotSame($first, $fixture->identity('email@acme.ru'));
        });
    }

    #[Group('identity-integration')]
    public function test_invitation_transport_does_not_identify_the_recipient(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $inviter = $fixture->identity('delivery@example.test', '+79999999999');
            $invitee = $fixture->identity('signed-in@example.test', '+79999999999');
            $alpha = $fixture->account($inviter, 'alpha');
            $role = UuidV7::generate();
            $service = $fixture->app->make(InvitationService::class);
            $key = $fixture->app->make(Ed25519AssertionIssuer::class)->prepare();
            $issued = $service->issue($alpha['account'], $alpha['company'], $role, $inviter, 'delivery@example.test', 3600, $key);
            self::assertSame(2, $fixture->db->table('identity.cp_identities')->count());

            $tenant = $this->createMock(TenantInvitationAcceptor::class);
            $tenant->expects(self::once())->method('accept')
                ->with($alpha['account'], $alpha['company'], $role, $issued['invitation_id'], $invitee);
            $fixture->app->instance(TenantInvitationAcceptor::class, $tenant);
            $fixture->login('signed-in@example.test');
            $headers = ['Idempotency-Key' => 'accept-same-delivery-email'];
            $reply = $fixture->call('POST', '/api/v1/identity/invitations/accept', ['invitation_token' => $issued['invitation_token']], $headers);
            self::assertSame(200, $reply->getStatusCode());
            self::assertSame($invitee, $fixture->body($reply)['org_user_id']);
            $retry = $fixture->call('POST', '/api/v1/identity/invitations/accept', ['invitation_token' => $issued['invitation_token']], $headers);
            self::assertEquals($fixture->body($reply), $fixture->body($retry));
            $secondCommand = $fixture->call('POST', '/api/v1/identity/invitations/accept', ['invitation_token' => $issued['invitation_token']],
                ['Idempotency-Key' => 'attempt-second-acceptance']);
            self::assertSame(409, $secondCommand->getStatusCode());
            $problem = $fixture->body($secondCommand);
            self::assertSame('identity.invitation_already_accepted', $problem['error_code']);
            self::assertSame('invitation_already_accepted', $problem['legacy_error_code']);
            self::assertSame(2, $fixture->db->table('identity.cp_identity_accounts')->where('account_id', $alpha['account'])->count());
        });
    }

    #[Group('identity-integration')]
    public function test_profile_replay_increments_version_once_and_outbox_contains_no_raw_pii(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $identity = $fixture->identity();
            $fixture->account($identity, 'alpha');
            $fixture->login();
            $change = ['full_name' => 'New display name', 'phone' => '+79991234567', 'locale' => 'en'];
            $key = ['Idempotency-Key' => 'profile-change'];
            $url = '/api/v1/identity/profile';
            $reply = $fixture->call('PATCH', $url, $change, $key);
            self::assertSame(200, $reply->getStatusCode());
            self::assertSame(2, $fixture->body($reply)['profile_version']);
            $repeat = $fixture->call('PATCH', $url, $change, $key);
            self::assertSame('true', $repeat->headers->get('FlexCrm-Idempotency-Replayed'));
            self::assertSame($fixture->body($reply), $fixture->body($repeat));
            $collision = $fixture->call('PATCH', $url, ['full_name' => 'Different name'], $key);
            self::assertSame(409, $collision->getStatusCode());
            $events = $fixture->eventPayloads('identity.profile.synced');
            self::assertCount(1, $events);
            self::assertEquals(['identity_id' => $identity, 'profile_version' => 2], $events[0]);
        });
    }

    #[Group('identity-integration')]
    public function test_tenant_cache_clear_preserves_sso(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $identity = $fixture->identity();
            $fixture->login();
            self::assertSame('tenant', config('cache.default'));
            self::assertSame(0, $fixture->app->make(ConsoleKernel::class)->call('cache:clear'));
            $reply = $fixture->call('GET', '/api/v1/auth/me');
            self::assertSame(200, $reply->getStatusCode());
            self::assertSame($identity, $fixture->body($reply)['identity_id']);
        });
    }

    #[Group('identity-integration')]
    public function test_refresh_reuse_commits_global_revocation_and_invalidates_other_devices(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $identity = $fixture->identity();
            $fixture->account($identity, 'alpha');
            $first = $fixture->login();
            $fixture->cookies = [];
            $other = $fixture->login();
            $body = ['refresh_token' => $first['refresh_token']];
            $rotate = $fixture->call('POST', '/api/v1/auth/refresh', $body);
            self::assertSame(200, $rotate->getStatusCode());
            $successor = $fixture->body($rotate)['refresh_token'];
            self::assertNotSame($first['refresh_token'], $successor);
            $replay = $fixture->call('POST', '/api/v1/auth/refresh', $body);
            self::assertSame(401, $replay->getStatusCode());
            $problem = $fixture->body($replay);
            self::assertSame('identity.token_reuse_detected', $problem['error_code']);
            self::assertSame('token_reuse_detected', $problem['legacy_error_code']);
            self::assertSame(2, $fixture->db->table('identity.cp_identities')->where('id', $identity)->value('global_revocation_epoch'));
            $retry = $fixture->call('POST', '/api/v1/auth/refresh', $body, spa: false);
            self::assertSame(401, $retry->getStatusCode());
            $problem = $fixture->body($retry);
            self::assertSame('identity.token_reuse_detected', $problem['error_code']);
            self::assertSame('token_reuse_detected', $problem['legacy_error_code']);
            self::assertSame(2, $fixture->db->table('identity.cp_identities')->where('id', $identity)->value('global_revocation_epoch'));
            self::assertSame(0, $fixture->db->table('identity.cp_idp_sessions')->where('identity_id', $identity)->whereNull('revoked_at')->count());
            self::assertSame(0, $fixture->db->table('identity.cp_refresh_tokens')->where('identity_id', $identity)->whereNull('revoked_at')->count());
            foreach ([$successor, $other['refresh_token']] as $refresh) {
                self::assertSame(401, $fixture->call('POST', '/api/v1/auth/refresh', ['refresh_token' => $refresh], spa: false)->getStatusCode());
            }
            self::assertSame('2', $fixture->app->make('redis')->connection('redis-central')->get('cp:rev:global:'.$identity));
        });
    }
}

final class IdentityFeatureHarness
{
    public const EMAIL = 'accountant@example.test';
    public const PASSWORD = 'A long initial password';
    public const ORIGIN = 'https://app.flex1.ru';

    public Application $app;
    public Connection $db;
    public array $cookies = [];
    private readonly string $directory;
    private array $previous = [];
    private int $ipSequence = 0;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir().'/flexcrm-p22-'.bin2hex(random_bytes(8));
        if (!mkdir($this->directory, 0700)) {
            throw new RuntimeException('Cannot create test-only identity key directory.');
        }
    }

    /** @param list<string> $additionalMigrations */
    public static function with(callable $test, bool $cached = false, array $additionalMigrations = []): void
    {
        $fixture = new self();
        $provisioner = null;
        $database = null;
        try {
            $guard = TestGuardConfig::forPrefix('flexcrm');
            $host = self::env('TEST_PGHOST');
            $guard->assertEnvironmentAndHost($host);
            $name = 'flexcrm_test_'.$guard->runId().'_cp';
            $port = self::env('TEST_PGPORT');
            $admin = self::env('TEST_PGUSERNAME');
            $password = getenv('TEST_PGPASSWORD') ?: '';
            $catalog = (new PostgresAdmin($host, $port, self::env('TEST_PGMAINTENANCE_DB'), $admin, $password))->catalog();
            $provisioner = new GuardedPostgresProvisioner($guard, $catalog, new TestRunJournal($guard));
            $provisioner->create($name, 'template0');
            $database = $name;
            $target = (new PostgresAdmin($host, $port, $name, $admin, $password))->catalog()->pdo();
            $target->exec('ALTER DATABASE "'.$name.'" OWNER TO cp_owner');
            $target->exec('CREATE SCHEMA provisioning AUTHORIZATION cp_owner');
            $target->exec('CREATE SCHEMA cp_integration AUTHORIZATION cp_owner');
            $target->exec('GRANT USAGE, CREATE ON SCHEMA cp_integration TO cp_migrator');

            $fixture->app = $fixture->boot($cached);
            $config = $fixture->app->make('config');
            foreach (['control_plane' => 'cp_migrator', 'pgsql' => 'cp_runtime'] as $connection => $role) {
                $config->set('database.connections.'.$connection, array_replace($config->get('database.connections.'.$connection), [
                    'url' => null, 'host' => $host, 'port' => $port, 'database' => $name,
                    'username' => $role, 'password' => self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($role)),
                ]));
            }
            $manager = $fixture->app->make('db');
            $migrator = $fixture->app->make('migrator');
            $migrator->setConnection('control_plane');
            $migrator->getRepository()->createRepository();
            $migrations = $fixture->app->databasePath('migrations');
            $migrator->run([
                $migrations.'/2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php',
                $migrations.'/2026_01_01_000003_add_global_identity_auth_state.php',
                ...array_map(static fn (string $file): string => $migrations.'/'.$file, $additionalMigrations),
            ]);
            $installer = require dirname(__DIR__, 5).'/apps/central/vendor/flexcms/outbox/database/migrations/integration_schema_installer.php';
            $manager->connection('control_plane')->transaction(static function (Connection $db) use ($installer): void {
                $db->unprepared('SET LOCAL ROLE cp_owner');
                $installer->install($db, schema: 'cp_integration', ownerRole: 'cp_owner',
                    roleToCellMap: ['cp_runtime' => 'central', 'cp_worker' => 'central'],
                    executeRoles: ['cp_runtime'], workerRoles: ['cp_worker']);
            });
            $manager->purge('control_plane');
            $config->set('database.connections.control_plane.username', 'cp_runtime');
            $config->set('database.connections.control_plane.password', self::env('FLEXCRM_DB_PASSWORD_CP_RUNTIME'));
            $fixture->db = $manager->connection('control_plane');
            $test($fixture);
        } finally {
            Carbon::setTestNow();
            if (isset($fixture->app)) {
                foreach (['pgsql', 'control_plane'] as $name) {
                    $fixture->app->make('db')->purge($name);
                }
            }
            try {
                if ($database !== null) {
                    $provisioner->drop($database, $database);
                }
            } finally {
                $fixture->cleanup();
            }
        }
    }

    public function identity(string $email = self::EMAIL, ?string $phone = null): string
    {
        return $this->app->make(IdentityService::class)->create($email, 'Test Accountant', $phone, self::PASSWORD);
    }

    /** @return array{account: string, company: string, incarnation: string} */
    public function account(string $owner, string $slug): array
    {
        $account = UuidV7::generate();
        $company = UuidV7::generate();
        $incarnation = bin2hex(random_bytes(16));
        $this->db->table('provisioning.cp_accounts')->insert([
            'id' => $account, 'slug' => $slug, 'owner_identity_id' => $owner, 'signup_key' => 'test-'.$account,
            'tenant_resource_ref' => 'pg:'.$account, 'org_mode' => 'single', 'base_plan_version' => 'test-v1', 'status' => 'active',
        ]);
        $this->db->table('provisioning.cp_control_routes')->insert([
            'account_id' => $account, 'cluster_id' => UuidV7::generate(), 'database_name' => 'acc_'.bin2hex(random_bytes(8)),
            'incarnation' => $incarnation, 'route_revision' => 'r1', 'recovery_generation' => bin2hex(random_bytes(16)),
            'route_state' => 'active', 'pooler_dsn_ref' => 'secret://test/pooler', 'direct_dsn_ref' => 'secret://test/direct',
        ]);
        $this->db->table('identity.cp_identity_accounts')->insert([
            'identity_id' => $owner, 'account_id' => $account, 'last_company_id' => $company,
        ]);

        return compact('account', 'company', 'incarnation');
    }

    public function login(string $email = self::EMAIL, string $password = self::PASSWORD): array
    {
        TestCase::assertSame(204, $this->call('GET', '/sanctum/csrf-cookie')->getStatusCode());
        $response = $this->call('POST', '/api/v1/auth/login', ['email' => $email, 'password' => $password, 'device_name' => 'Acceptance']);
        TestCase::assertSame(200, $response->getStatusCode(), $response->getContent());

        return $this->body($response);
    }

    public function call(string $method, string $path, array $data = [], array $headers = [], bool $spa = true, ?string $raw = null): Response
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $this->clientIp()];
        $csrf = $this->cookies['XSRF-TOKEN'] ?? null;
        if ($spa) {
            $server['HTTP_ORIGIN'] = self::ORIGIN;
            if ($csrf !== null) {
                $server['HTTP_X_XSRF_TOKEN'] = $csrf;
            }
        }
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create('https://id.flex1.ru'.$path, $method, [], $spa ? $this->cookies : [], [], $server, $raw ?? json_encode($data, JSON_THROW_ON_ERROR));
        $this->app->make('auth')->forgetGuards();
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('cookie')->flushQueuedCookies();
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        if ($spa) {
            foreach ($response->headers->getCookies() as $cookie) {
                if ($cookie->isCleared()) {
                    unset($this->cookies[$cookie->getName()]);
                } else {
                    $this->cookies[$cookie->getName()] = $cookie->getValue();
                }
            }
        }

        return $response;
    }

    public function wire(string $operation, array $account, string $actor, string $role, array $payload, ?string $key = null): Response
    {
        $path = '/internal/v1/identity/'.$operation;
        $route = new WireOperation('cp.identity.'.str_replace('-', '_', $operation), 'POST', $path, $key !== null, true);
        $headers = new WireHeaderConfig(
            'FlexCrm', 'crm', $this->app['config']->get('wire.cells'), $this->app['config']->get('wire.control_plane_cell'),
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
        );
        $context = WireContext::fromClaims([
            'account_id' => $account['account'], 'incarnation' => $account['incarnation'], 'company_id' => $account['company'],
            'company_mode' => ScopeMode::Scoped->value, 'actor_id' => $actor, 'active_role_id' => $role, 'active_role_slug' => 'owner',
            'role_revision' => 1, 'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1,
            'issuer_cell' => 'crm', 'audience_cell' => 'central', 'issued_at_unix_ms' => 1,
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 1,
        ], $headers);
        $protocol = new WireProtocol($headers, new MountedWireKeys(new FileSecrets($this->directory)));
        $request = $protocol->request($route, $context, UuidV7::generate(), $key, json_encode($payload, JSON_THROW_ON_ERROR),
            10000, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');
        $requestHeaders = array_diff_key($request->headers, ['Content-Type' => true]);

        return $this->call('POST', $path, headers: $requestHeaders, spa: false, raw: $request->body);
    }

    public function eventPayloads(string $type): array
    {
        $catalog = (new PostgresAdmin(self::env('TEST_PGHOST'), self::env('TEST_PGPORT'),
            $this->db->getDatabaseName(), self::env('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: ''))->catalog();
        $query = $catalog->pdo()->prepare('SELECT payload_jcs FROM cp_integration.events WHERE event_type = ?');
        $query->execute([$type]);

        return array_map(static fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR),
            $query->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function body(Response $response): array
    {
        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function boot(bool $cached): Application
    {
        $cell = dirname(__DIR__, 3);
        if (!is_file($cell.'/vendor/autoload.php')) {
            throw new RuntimeException('Install the central Composer dependencies before running identity acceptance.');
        }
        require_once $cell.'/vendor/autoload.php';
        require_once dirname($cell, 2).'/modules/central/Identity/src/Infrastructure/GlobalIdentityServiceProvider.php';
        $this->put('APP_CONFIG_CACHE', $this->directory.'/config.php');
        $this->put('APP_PACKAGES_CACHE', $this->directory.'/packages.php');
        $this->put('APP_SERVICES_CACHE', $this->directory.'/services.php');
        $this->put('DB_USERNAME', 'cp_runtime');
        $this->put('APP_KEY', 'base64:'.base64_encode(random_bytes(32)));
        $this->put('CORS_ALLOWED_ORIGINS', self::ORIGIN);
        $this->put('SANCTUM_STATEFUL_DOMAINS', 'app.flex1.ru');
        $redisHost = self::env('FLEXCRM_IDENTITY_TEST_REDIS_HOST');
        TestGuardConfig::forPrefix('flexcrm')->assertEnvironmentAndHost($redisHost);
        $this->put('REDIS_HOST', $redisHost);
        $this->put('REDIS_PORT', self::env('FLEXCRM_IDENTITY_TEST_REDIS_PORT'));
        $this->put('REDIS_CLIENT', 'phpredis');
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $pair = sodium_crypto_sign_seed_keypair($seed);
        $keys = ['active' => 'test', 'keys' => ['test' => base64_encode($seed)]];
        file_put_contents($this->directory.'/signing.json', json_encode($keys, JSON_THROW_ON_ERROR));
        $keys['keys']['test'] = base64_encode(sodium_crypto_sign_publickey($pair));
        file_put_contents($this->directory.'/verification.json', json_encode($keys, JSON_THROW_ON_ERROR));
        foreach (['crm', 'central'] as $issuer) {
            file_put_contents($this->directory.'/'.$issuer.'.json', json_encode([
                'active' => 'test', 'keys' => ['test' => base64_encode(random_bytes(32))],
            ], JSON_THROW_ON_ERROR));
        }
        return self::bootWithRestoredHandlers(function () use ($cell, $cached): Application {
            $app = require $cell.'/bootstrap/app.php';
            if ($cached) {
                TestCase::assertSame(0, $app->make(ConsoleKernel::class)->call('config:cache'));
                $app = require $cell.'/bootstrap/app.php';
            }
            $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
                $app->make('config')->set('auth_idp.key_directory', $this->directory);
                $app->make('config')->set('auth_idp.wire_key_directory', $this->directory);
                $app->register(GlobalIdentityServiceProvider::class);
            });
            $app->make(ConsoleKernel::class)->bootstrap();
            TestCase::assertSame($cached, $app->configurationIsCached());

            return $app;
        });
    }

    public static function bootWithRestoredHandlers(callable $boot): Application
    {
        $originalErrorHandler = get_error_handler();
        $originalExceptionHandler = get_exception_handler();
        $reportingLevel = error_reporting();
        try {
            return $boot();
        } finally {
            while (($handler = get_error_handler()) !== null && $handler !== $originalErrorHandler) {
                restore_error_handler();
            }
            while (($handler = get_exception_handler()) !== null && $handler !== $originalExceptionHandler) {
                restore_exception_handler();
            }
            error_reporting($reportingLevel);
        }
    }

    public function rotateClientIp(): void
    {
        ++$this->ipSequence;
    }

    private function clientIp(): string
    {
        $digest = hash('sha256', $this->directory.'|'.$this->ipSequence);

        return '198.18.'.hexdec(substr($digest, 0, 2)).'.'.hexdec(substr($digest, 2, 2));
    }

    private function put(string $name, string $value): void
    {
        $this->previous[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        putenv($name.'='.$value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    private function cleanup(): void
    {
        foreach ($this->previous as $name => [$value, $env, $server]) {
            putenv($value === false ? $name : $name.'='.$value);
            unset($_ENV[$name], $_SERVER[$name]);
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
        }
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    private static function env(string $name): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : throw new RuntimeException('Missing acceptance setting '.$name);
    }
}
