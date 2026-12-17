<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Provisioning;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\PostgresCatalog;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexCrm\Modules\Provisioning\Application\ProvisionAccountHandler;
use FlexCrm\Modules\Provisioning\Infrastructure\PostgresProvisioningCatalog;
use FlexCrm\Modules\Provisioning\Application\SagaWatchdogService;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Infrastructure\NullEntitlementSeedingStub;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningWireCodec;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\StagingTemplateProvisioner;
use FlexCrm\Modules\Provisioning\Infrastructure\PostCloneVerifier;
use FlexCrm\Modules\Provisioning\Presentation\Http\ProvisionAccountController;
use FlexCrm\Modules\Provisioning\Presentation\Http\ProvisionAccountRequest;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\FileRecoveryAnchor;

require_once dirname(__DIR__, 5).'/packages/runtime/src/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexCrm\\Modules\\Provisioning\\';
    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__, 5).'/modules/central/Provisioning/src/'
            .str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
});

final class ProvisionSagaIdempotencyTest extends TestCase
{
    public function test_jcs_digest_ignores_wire_attempt_and_object_order_but_covers_plan_and_slug(): void
    {
        $body = ProvisioningTestInput::payload();
        $original = ProvisioningTestInput::decode(ProvisioningTestInput::json($body));
        $body['operation_id'] = UuidV7::generate();
        $body['entitlements'] = array_reverse($body['entitlements'], preserve_keys: true);
        $body['owner'] = array_reverse($body['owner'], preserve_keys: true);
        $reordered = ProvisioningTestInput::decode(ProvisioningTestInput::json(array_reverse($body, preserve_keys: true)));
        self::assertSame($original->inputHash, $reordered->inputHash);
        self::assertNotSame($original->operationId, $reordered->operationId);
        $projected = array_intersect_key($body, array_flip(['signup_key', 'owner', 'account', 'entitlements']));
        $expected = (new JcsCanonicalizer())->canonicalize(ProvisioningTestInput::json($projected), zeroFloat: true);
        self::assertSame(JcsDigest::ofCanonical($expected)->value, $original->inputHash);
        $body['entitlements']['base_plan_version'] = 'another_plan';
        self::assertNotSame($original->inputHash, ProvisioningTestInput::decode(ProvisioningTestInput::json($body))->inputHash);
        $body['entitlements']['base_plan_version'] = 'solo@2026-01';
        $body['account']['slug'] = 'different-slug';
        self::assertNotSame($original->inputHash, ProvisioningTestInput::decode(ProvisioningTestInput::json($body))->inputHash);
    }

    public function test_signed_boundary_rejects_duplicate_members_bad_proof_and_non_decimal_quota(): void
    {
        $input = new ProvisioningTestInput();
        try {
            $body = ProvisioningTestInput::payload();
            $json = ProvisioningTestInput::json($body);
            $request = $input->signed($json, $body['signup_key']);
            $boundary = new ProvisionAccountRequest(new Repository(['provisioning' => ['signing_key_directory' => $input->directory]]));
            self::assertSame($body['operation_id'], $boundary->command($request)->operationId);

            $body['entitlements']['quota_overrides'] = (object) ['org.seats.max' => 1];
            $invalidInteger = $input->signed(ProvisioningTestInput::json($body), $body['signup_key']);
            $float = str_replace('"org.seats.max":1', '"org.seats.max":1.5', $invalidInteger->getContent());
            $duplicate = str_replace('"name":"Example"', '"name":"Example","na\\u006de":"Duplicate"', $json);
            $badDigest = clone $request;
            $badDigest->headers->set('FlexCrm-Content-Digest', 'jcs-sha256-v1:'.str_repeat('0', 64));
            $noMtls = clone $request;
            $noMtls->server->remove('SSL_CLIENT_VERIFY');
            $noMtls->headers->set('SSL_CLIENT_VERIFY', 'SUCCESS');
            $wrongKey = $input->signed($json, 'other-signup-key');
            $tampered = clone $request;
            $tampered->headers->set('traceparent', '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01');

            foreach ([
                [$input->signed($duplicate, $body['signup_key'], digestSource: $json), 'invalid_json', 400],
                [$input->signed($float, $body['signup_key'], digestSource: $json), 'invalid_json', 400],
                [$invalidInteger, 'validation_failed', 422],
                [$noMtls, 'client_certificate_required', 401],
                [$input->signed($json, $body['signup_key'], at: time() - 31), 'invalid_signature', 401],
                [$badDigest, 'invalid_content_digest', 400],
                [$wrongKey, 'invalid_idempotency_key', 400],
                [$tampered, 'invalid_signature', 401],
            ] as [$invalid, $code, $status]) {
                try {
                    $boundary->command($invalid);
                    self::fail('Invalid signed request was accepted.');
                } catch (DomainProblem $failure) {
                    self::assertSame('provisioning.'.$code, $failure->errorCode);
                    self::assertSame($code, $failure->legacyV1Code());
                    $response = ProvisionAccountRequest::problem($invalid, $failure);
                    self::assertSame($status, $response->getStatusCode());
                    self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
                    $schema = file_get_contents(dirname(__DIR__, 5).'/contracts/_shared/problem-details.v2.schema.json');
                    self::assertTrue((new Validator())->validate(json_decode($response->getContent()), $schema)->isValid());
                }
            }
        } finally {
            $input->close();
        }
    }

    public function test_contract_examples_and_signed_snapshot_preserve_exact_limits(): void
    {
        $schema = json_decode(file_get_contents(dirname(__DIR__, 5).'/contracts/central/wire/provisioning.schema.json'));
        $validator = new Validator();
        foreach ($schema->{'$defs'}->ProvisionAccountCommand->examples as $example) {
            self::assertTrue($validator->validate($example, $schema)->isValid());
            self::assertSame($example->signup_key, ProvisioningTestInput::decode(ProvisioningTestInput::json($example))->signupKey);
        }
        $keys = new ProvisioningTestInput();
        try {
            $body = ProvisioningTestInput::payload();
            $body['entitlements']['quota_overrides'] = (object) [
                'org.seats.max' => '9007199254740993.00000001', 'crm.deals.max' => null,
            ];
            $command = ProvisioningTestInput::decode(ProvisioningTestInput::json($body));
            $adapter = new NullEntitlementSeedingStub(new Repository(['provisioning' => ['signing_key_directory' => $keys->directory]]));
            $snapshot = $adapter->snapshot($command, UuidV7::generate());
            $contents = json_decode($snapshot['payload'], flags: JSON_THROW_ON_ERROR);
            self::assertSame('9007199254740993.00000001', $contents->limits->{'org.seats.max'});
            self::assertNull($contents->limits->{'crm.deals.max'});
            $public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($keys->secret));
            self::assertTrue(sodium_crypto_sign_verify_detached(hex2bin($snapshot['signature']), $snapshot['payload'], $public));
            $contents->signature_ed25519 = base64_encode(hex2bin($snapshot['signature']));
            $snapshotSchema = file_get_contents(dirname(__DIR__, 5).'/contracts/_shared/entitlement-snapshot.schema.json');
            self::assertTrue($validator->validate($contents, $snapshotSchema)->isValid());
        } finally {
            $keys->close();
        }
    }

    public function test_route_and_catalog_bindings_resolve_without_a_database_connection(): void
    {
        $app = new Application(dirname(__DIR__, 3));
        $app->instance('config', new Repository());
        $app->instance('db', new DatabaseManager($app, new ConnectionFactory($app)));
        TenantDatabaseCloner::registerWorker($app);
        $router = new Router(new Dispatcher($app), $app);
        ProvisionAccountController::routes($router);
        $routes = $router->getRoutes();
        self::assertSame('internal/v1/provisioning/accounts', $routes->getByName('cp.provisioning.provision_account')->uri());
        self::assertSame('internal/v1/provisioning/sagas/{id}', $routes->getByName('cp.provisioning.get_saga')->uri());
        self::assertInstanceOf(ProvisionAccountHandler::class, $app->make(ProvisionAccountHandler::class));
        self::assertSame([], $app->make(DatabaseManager::class)->getConnections());
    }

    public function test_holding_order_is_validated_before_admission(): void
    {
        $body = ProvisioningTestInput::payload();
        $body['account']['org_mode'] = 'holding';
        $body['account']['initial_companies'] = [
            ['code' => 'leaf', 'parent_code' => 'head', 'name' => 'Branch', 'kind' => 'branch', 'is_primary' => true],
            ['code' => 'head', 'name' => 'Holding', 'kind' => 'holding_root'],
        ];
        $command = ProvisioningTestInput::decode(ProvisioningTestInput::json($body));
        self::assertSame(['head', 'leaf'], array_column($command->companies(), 'code'));
        $body['account']['initial_companies'][0]['parent_code'] = 'leaf';
        $this->expectException(DomainProblem::class);
        $this->expectExceptionCode(422);
        ProvisioningTestInput::decode(ProvisioningTestInput::json($body));
    }

    #[Group('provisioning_pg')]
    public function test_sealed_template_requires_the_catalog_identity_and_a_trusted_digest_on_the_clone(): void
    {
        $fixture = ProvisioningPgFixture::open();
        try {
            $template = $fixture->db->table('provisioning.tenant_pg_templates')->sole();
            $cloner = $fixture->app->make(TenantDatabaseCloner::class);
            $management = $cloner->management($fixture->cluster);
            $account = UuidV7::generate();
            $resource = (object) [
                'database_name' => 'acc_'.bin2hex(random_bytes(8)).'_sim_'.TenantDatabaseCloner::simulationRunId(),
                'cluster_id' => $fixture->cluster, 'template_version' => $template->version,
                'resource_ref' => 'account:'.$account, 'incarnation' => UuidV7::generate(),
                'recovery_generation' => bin2hex(random_bytes(16)),
            ];
            $clone = static function (object $candidate) use ($cloner, $management, $resource, $fixture): void {
                $cloner->clone(
                    $management, $resource, $candidate, static function (array $marker): void {
                        self::assertSame('tenant.binding/1', $marker['protocol']);
                    },
                    static function (string $oid) use ($fixture, $resource): void {
                        $fixture->trackClone($resource->database_name, $oid);
                    },
                    static function (): void {}, isSimResource: true,
                );
            };
            foreach (['id' => UuidV7::generate(), 'schema_hash' => hash('sha256', 'wrong schema')] as $field => $value) {
                $wrong = clone $template;
                $wrong->{$field} = $value;
                try {
                    $clone($wrong);
                    self::fail('The sealed template accepted an incorrect '.$field);
                } catch (RuntimeException $error) {
                    self::assertSame('Sealed source does not match the catalog identity.', $error->getMessage());
                }
                self::assertSame(0, $fixture->physicalCount($resource->database_name));
            }

            $config = $fixture->app['config'];
            $keys = $config->get('tenant_postgres.template_public_keys');
            $untrusted = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
            $config->set('tenant_postgres.template_public_keys', array_fill_keys(
                array_keys($keys), rtrim(strtr(base64_encode($untrusted), '+/', '-_'), '='),
            ));
            try {
                $clone($template);
                self::fail('A clone signed with an untrusted key was stamped.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('Invalid Ed25519 schema_digest signature', $error->getMessage());
                $marker = PostCloneVerifier::readMarker($cloner->tenant($resource, 'management'));
                self::assertSame('template:'.$template->db_name, $marker['resource_ref']);
            } finally {
                $config->set('tenant_postgres.template_public_keys', $keys);
            }

            $resource->database_name = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.TenantDatabaseCloner::simulationRunId();
            $clone($template);
            self::assertSame(PostCloneVerifier::expected($resource), PostCloneVerifier::readMarker($cloner->tenant($resource, 'management')));
            self::assertFalse((new StagingTemplateProvisioner())->physicalTemplate($management, $template->db_name)['allow_connections']);
        } finally {
            $fixture->close();
        }
    }

    #[Group('provisioning_pg')]
    public function test_admission_replay_and_payload_drift_with_exactly_one_tenant_database(): void
    {
        $fixture = ProvisioningPgFixture::open();
        try {
            $body = ProvisioningTestInput::payload();
            $admission = $fixture->admit($body);
            self::assertSame('RECEIVED', $admission['state']);
            $body['operation_id'] = UuidV7::generate();
            $inFlight = $fixture->admit($body);
            self::assertTrue($inFlight['replayed']);
            self::assertSame($admission['operation_id'], $inFlight['operation_id']);
            $fixture->awaitInitialLease($admission['saga_id']);
            self::assertSame(1, $fixture->watchdog()->tick(id: $admission['saga_id']));
            $completed = $fixture->status($admission['saga_id']);
            self::assertSame('COMPLETED', $completed['state']);
            $replay = $fixture->admit(array_reverse($body, preserve_keys: true), 200);
            self::assertTrue($replay['replayed']);
            foreach (['account_id', 'db_name', 'incarnation', 'primary_company_id', 'activated_at'] as $field) {
                self::assertSame($completed[$field], $replay[$field]);
            }
            self::assertSame(1, $fixture->physicalCount($replay['db_name']));
            self::assertSame(1, $fixture->db->table(PostgresProvisioningCatalog::ACCOUNTS)->count());
            self::assertSame(1, $fixture->activationEventCount());
            $drift = $body;
            $drift['entitlements']['base_plan_version'] = 'another_plan';
            self::assertSame('signup_key_conflict', $fixture->admit($drift, 409)['error_code']);
            $drift = $body;
            $drift['account']['slug'] = 'different-slug';
            self::assertSame('signup_key_conflict', $fixture->admit($drift, 409)['error_code']);
            $drift = $body;
            $drift['scenario_preset'] = 'different_preset';
            self::assertSame('signup_key_conflict', $fixture->admit($drift, 409)['error_code']);
            $json = ProvisioningTestInput::json($body);
            $duplicate = str_replace('"name":"Example"', '"name":"Example","name":"Other"', $json);
            $invalid = $fixture->request($fixture->keys->signed($duplicate, $body['signup_key'], digestSource: $json));
            self::assertSame(400, $invalid->getStatusCode());
        } finally {
            $fixture->close();
        }
    }

    #[Group('provisioning_pg')]
    public function test_eight_contending_admissions_cannot_allocate_two_databases(): void
    {
        $fixture = ProvisioningPgFixture::open();
        try {
            $body = ProvisioningTestInput::payload();
            $fixture->disconnect();
            $workers = [];
            for ($index = 0; $index < 8; $index++) {
                [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                $pid = pcntl_fork();
                self::assertGreaterThanOrEqual(0, $pid);
                if ($pid === 0) {
                    fclose($parent);
                    fread($child, 1);
                    try {
                        $response = $fixture->post($body);
                        fwrite($child, ProvisioningTestInput::json([$response->getStatusCode(), json_decode($response->getContent(), true)]));
                    } catch (\Throwable) {
                        fwrite($child, '[500,{}]');
                    } finally {
                        fclose($child);
                        // This child inherits the parent's database-cleanup shutdown handler.
                        posix_kill(getmypid(), SIGKILL);
                    }
                }
                fclose($child);
                stream_set_timeout($parent, 10);
                $workers[$pid] = $parent;
            }
            foreach ($workers as $socket) {
                fwrite($socket, '1');
            }
            $results = [];
            foreach ($workers as $pid => $socket) {
                $bytes = stream_get_contents($socket);
                fclose($socket);
                pcntl_waitpid($pid, $status);
                $results[] = $bytes;
            }
            $sagas = [];
            foreach ($results as $bytes) {
                [$http, $receipt] = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
                if ($http === 202) {
                    $sagas[] = $receipt['saga_id'];
                } else {
                    self::assertSame(409, $http);
                    self::assertSame('command_in_progress', $receipt['error_code']);
                }
            }
            self::assertNotEmpty($sagas);
            self::assertCount(1, array_unique($sagas));
            $fixture->awaitInitialLease($sagas[0]);
            self::assertSame(1, $fixture->watchdog()->tick(id: $sagas[0]));
            $receipt = $fixture->status($sagas[0]);
            self::assertSame('COMPLETED', $receipt['state']);
            self::assertSame(1, $fixture->db->table(PostgresProvisioningCatalog::SAGAS)->count());
            self::assertSame(1, $fixture->physicalCount($receipt['db_name']));
        } finally {
            $fixture->close();
        }
    }
}

final class ProvisioningTestInput
{
    public const string TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
    public readonly string $directory;
    public readonly string $secret;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir().'/flexcrm-provisioning-'.bin2hex(random_bytes(12));
        if (!mkdir($this->directory, 0700)) {
            throw new RuntimeException('Could not create private test key directory.');
        }
        $this->secret = random_bytes(32);
        foreach (['provisioning.json', 'entitlement-snapshot.json'] as $file) {
            $path = $this->directory.'/'.$file;
            file_put_contents($path, self::json(['active' => 'test-key', 'keys' => ['test-key' => base64_encode($this->secret)]]));
            chmod($path, 0600);
        }
    }

    public static function payload(): array
    {
        $tag = bin2hex(random_bytes(6));

        return [
            'operation_id' => UuidV7::generate(), 'signup_key' => 'signup:'.$tag,
            'owner' => ['email' => $tag.'@example.test', 'full_name' => 'Example Owner'],
            'account' => [
                'slug' => 'example-'.$tag, 'display_name' => 'Example', 'org_mode' => 'single',
                'initial_companies' => [['name' => 'Example', 'kind' => 'legal_entity']],
            ],
            'entitlements' => [
                'base_plan_version' => 'solo@2026-01', 'funding_mode' => 'pre_billing_stub',
                'vertical_slots' => [], 'quota_overrides' => (object) [],
            ],
            'scenario_preset' => null,
        ];
    }

    public function signed(
        string $body, ?string $key, string $method = 'POST', string $path = '/internal/v1/provisioning/accounts',
        ?int $at = null, ?string $digestSource = null,
    ): Request {
        $at ??= time();
        $digest = JcsDigest::ofCanonical((new JcsCanonicalizer())->canonicalize($digestSource ?? ($body === '' ? '{}' : $body), true))->value;
        $signing = implode("\n", ['provisioning-v1', 'test-key', (string) $at, $method, $path, $key ?? '', $digest, self::TRACE]);
        $request = Request::create($path, $method, server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'SSL_CLIENT_VERIFY' => 'SUCCESS', 'HTTP_TRACEPARENT' => self::TRACE,
            'HTTP_FLEXCRM_CONTENT_DIGEST' => $digest,
            'HTTP_FLEXCRM_SIGNATURE' => 'v1;kid=test-key;ts='.$at.';sig='.hash_hmac('sha256', $signing, $this->secret),
        ], content: $body);
        if ($key !== null) {
            $request->headers->set('Idempotency-Key', $key);
        }

        return $request;
    }

    public static function decode(string $json): ProvisionAccountCommand
    {
        require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Infrastructure/ProvisioningWireCodec.php';

        return ProvisioningWireCodec::fromCanonical(ProvisioningWireCodec::canonical($json));
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    public function close(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }
}

/** Runs only against the disposable Phase 10 PostgreSQL 19 cluster with a P2.6-migrated template. */
final class ProvisioningPgFixture
{
    public Application $app;
    public Connection $db;
    public ProvisioningTestInput $keys;
    public string $cluster;
    private PostgresCatalog $catalog;
    private PostgresCatalog $controlCatalog;
    private GuardedPostgresProvisioner $provisioner;
    private string $database;
    /** @var array<string, string> */
    private array $clones = [];

    public static function open(bool $liveEntitlements = false): self
    {
        $fixture = new self();
        $fixture->keys = new ProvisioningTestInput();
        try {
            $fixture->setUp($liveEntitlements);
            return $fixture;
        } catch (\Throwable $failure) {
            $fixture->close();
            throw $failure;
        }
    }

    private function setUp(bool $liveEntitlements): void
    {
        $host = self::env('TEST_PGHOST');
        $port = self::env('TEST_PGPORT');
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $guard->assertEnvironmentAndHost($host);
        if ($port !== '5432') {
            throw new RuntimeException('Provisioning acceptance requires direct PostgreSQL port 5432.');
        }
        $admin = self::env('TEST_PGUSERNAME');
        $password = getenv('TEST_PGPASSWORD') ?: '';
        $maintenance = self::env('TEST_PGMAINTENANCE_DB');
        $this->catalog = (new PostgresAdmin($host, $port, $maintenance, $admin, $password))->catalog();
        $this->provisioner = new GuardedPostgresProvisioner($guard, $this->catalog, new TestRunJournal($guard));
        $name = 'flexcrm_test_'.$guard->runId().'_cp';
        $this->provisioner->create($name);
        $this->database = $name;
        $this->controlCatalog = (new PostgresAdmin($host, $port, $name, $admin, $password))->catalog();
        $target = $this->controlCatalog->pdo();
        $target->exec('ALTER DATABASE "'.$name.'" OWNER TO cp_owner');
        $target->exec('CREATE SCHEMA integration AUTHORIZATION cp_owner');
        $target->exec('GRANT USAGE, CREATE ON SCHEMA integration TO cp_migrator');
        $target->exec('CREATE SCHEMA provisioning AUTHORIZATION cp_owner');
        $target->exec('GRANT USAGE, CREATE ON SCHEMA provisioning TO cp_migrator');

        $cell = dirname(__DIR__, 3);
        try {
            $this->app = require $cell.'/bootstrap/app.php';
            $this->app->make(ConsoleKernel::class)->bootstrap();
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }
        ProvisionAccountController::routes($this->app->make('router'));
        $config = $this->app->make('config');
        $connection = array_replace($config->get('database.connections.control_plane'), [
            'url' => null, 'host' => $host, 'port' => $port, 'database' => $name,
            'username' => 'cp_migrator', 'password' => self::rolePassword('cp_migrator'),
        ]);
        $config->set('database.connections.control_plane', $connection);
        $config->set('database.connections.tenant_pg_catalog', $connection);
        $migrator = $this->app->make('migrator');
        $migrator->setConnection('control_plane');
        $migrator->getRepository()->createRepository();
        $migrator->run([$this->app->databasePath('migrations')]);
        $installer = require dirname(__DIR__, 5).'/packages/outbox/database/migrations/integration_schema_installer.php';
        $manager = $this->app->make(DatabaseManager::class);
        $manager->connection('control_plane')->transaction(static function (Connection $db) use ($installer): void {
            $db->unprepared('SET LOCAL ROLE cp_owner');
            $installer->install($db, ownerRole: 'cp_owner', roleToCellMap: ['cp_worker' => 'central'],
                executeRoles: ['cp_worker'], workerRoles: ['cp_worker']);
        });
        $manager->purge('control_plane');
        $manager->purge('tenant_pg_catalog');
        $config->set('database.connections.control_plane', array_replace($connection, [
            'username' => 'cp_worker', 'password' => self::rolePassword('cp_worker'),
        ]));
        $this->db = $manager->connection('control_plane');

        $anchor = FileRecoveryAnchor::create($this->keys->directory.'/anchor.json');
        $this->app->instance(RecoveryAnchor::class, $anchor);
        TenantDatabaseCloner::registerWorker($this->app);
        if (!$liveEntitlements) {
            $this->app->bind(\FlexCrm\Modules\Provisioning\Contracts\EntitlementSeeder::class, NullEntitlementSeedingStub::class);
        }
        $this->db->table('provisioning.tenant_pg_control')->insert(['id' => 1, 'recovery_generation' => $anchor->generation()]);

        $version = (int) (getenv('FLEXCRM_P24_TEMPLATE_VERSION') ?: '1');
        $templateName = 'template_flexcrm_v'.$version;
        // TEST_PGMAINTENANCE_DB is the build catalog on the same direct PostgreSQL cluster.
        $source = $this->catalog->pdo();
        $ready = $source->prepare(<<<'SQL'
            SELECT id, db_name, version, status, schema_hash
              FROM provisioning.tenant_pg_templates
             WHERE db_name = ? AND version = ? AND status = 'ready'
            SQL);
        $ready->execute([$templateName, $version]);
        $rows = $ready->fetchAll(\PDO::FETCH_ASSOC);
        TestCase::assertCount(1, $rows);
        $template = $rows[0];
        $templates = new StagingTemplateProvisioner();
        $physical = $templates->physicalTemplate($source, $templateName);
        TestCase::assertNotNull($physical);
        TestCase::assertTrue($physical['is_template']);
        TestCase::assertFalse($physical['allow_connections']);
        TestCase::assertTrue($templates->matchesPhysical($physical, $template, $version));
        TestCase::assertSame((string) $physical['oid'], $physical['identity']['oid']);
        TestCase::assertSame('tenant.binding/1', $physical['identity']['marker']['protocol']);
        TestCase::assertSame('template:'.$templateName, $physical['identity']['marker']['resource_ref']);
        TestCase::assertNotEmpty($config->get('tenant_postgres.template_public_keys'));
        $this->db->table('provisioning.tenant_pg_templates')->insert($template);
        $this->cluster = UuidV7::generate();
        $this->db->table('provisioning.tenant_pg_clusters')->insert([
            'id' => $this->cluster, 'template_version' => $version, 'status' => 'active', 'capacity' => 500,
        ]);
        $config->set('provisioning.signing_key_directory', $this->keys->directory);
        $config->set('provisioning.clusters.'.$this->cluster, [
            'direct_host' => $host, 'sslmode' => 'disable', 'direct_dsn_ref' => 'test:direct', 'pooler_dsn_ref' => 'test:pooler',
            'management' => ['username' => $admin, 'password' => $password, 'database' => $maintenance],
            'maintenance' => ['username' => 'crm_core_maintenance', 'password' => self::rolePassword('crm_core_maintenance')],
            'runtime' => ['username' => 'crm_core_runtime', 'password' => self::rolePassword('crm_core_runtime')],
        ]);
    }

    public function request(Request $request): HttpResponse
    {
        return $this->app->make(HttpKernel::class)->handle($request);
    }

    public function post(array $body): HttpResponse
    {
        return $this->request($this->keys->signed(ProvisioningTestInput::json($body), $body['signup_key']));
    }

    public function admit(array $body, int $expected = 202): array
    {
        $response = $this->post($body);
        TestCase::assertSame($expected, $response->getStatusCode(), $response->getContent());

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function status(string $id): array
    {
        $response = $this->request($this->keys->signed('', null, 'GET', '/internal/v1/provisioning/sagas/'.$id));
        TestCase::assertSame(200, $response->getStatusCode(), $response->getContent());

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function awaitInitialLease(string $id): void
    {
        // The persisted timestamp has second precision and can round up by half a second.
        $this->db = $this->app->make(DatabaseManager::class)->connection('control_plane');
        $deadline = hrtime(true) + 1_000_000_000;
        do {
            if ($this->db->scalar(<<<'SQL'
                SELECT lease_owner IS NULL AND lease_expires_at <= pg_catalog.clock_timestamp()
                  FROM provisioning.cp_provisioning_sagas WHERE id = ?
                SQL, [$id]) === true) {
                return;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        TestCase::fail('Initial admission lease did not expire.');
    }

    public function watchdog(): SagaWatchdogService
    {
        return $this->app->make(SagaWatchdogService::class);
    }

    public function activationEventCount(): int
    {
        return (int) $this->controlCatalog->pdo()->query(
            "SELECT count(*) FROM integration.events WHERE event_type = 'tenancy.account.activated'",
        )->fetchColumn();
    }

    public function trackClone(string $name, string $oid): void
    {
        $this->clones[$name] = $oid;
    }

    public function physicalCount(string $name): int
    {
        return $this->catalog->ownership($name) === null ? 0 : 1;
    }

    public function disconnect(): void
    {
        if (isset($this->app)) {
            $manager = $this->app->make(DatabaseManager::class);
            foreach (['control_plane', 'tenant_pg_catalog', 'pgsql'] as $connection) {
                $manager->purge($connection);
            }
        }
    }

    public function close(): void
    {
        try {
            $this->disconnect();
            foreach ($this->clones as $name => $oid) {
                TestCase::assertSame($oid, (string) $this->catalog->ownership($name)['oid']);
                $this->provisioner->drop($name, $name);
            }
            if (isset($this->database)) {
                $this->provisioner->drop($this->database, $this->database);
            }
        } finally {
            $this->keys->close();
        }
    }

    private static function rolePassword(string $role): string
    {
        return self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('Missing PostgreSQL acceptance setting '.$name);
        }
        return $value;
    }
}
