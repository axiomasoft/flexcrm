<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Unit;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Testing\ModuleTestCase;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Audit\Application\Ports\AuditEncryptionIntents;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Ports\AuditSeals;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Contracts\AuditSubjectEncryption;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider;
use FlexCrm\Modules\Audit\Infrastructure\Security\JcsAuditCanonicalizer;
use FlexCrm\Modules\Audit\Infrastructure\Transport\AppendAuditWireEndpoint;
use FlexCrm\Modules\Audit\Presentation\Console\AuditMaintenanceCommands;
use FlexCrm\Modules\Audit\Presentation\Http\AuditRoutes;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture as Fixture;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\SchedulingMutex;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class EventsAuditRoutesTest extends ModuleTestCase
{
    private const TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
    private const INCARNATION = 'audit-test-incarnation';

    private array $previousEnv = [];
    private string $directory;
    private string $activeRole = Fixture::ROLE;
    private bool $voidEpochFence = false;
    private int $transactionLevel = 0;
    private array $inserted = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/audit-routes-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        foreach ([
            'AUDIT_SECRET_DIR' => $this->directory, 'FEED_WIRE_KEY_DIR' => $this->directory, 'COMMS_WIRE_KEY_DIR' => $this->directory,
            'AUDIT_ACCOUNT_ID' => Fixture::ACCOUNT, 'AUDIT_TENANT_INCARNATION' => self::INCARNATION,
            'AUDIT_TENANT_RESOURCE_REF' => 'audit-test-resource', 'AUDIT_TENANT_RECOVERY_GENERATION' => '1',
            'AUDIT_PII_ENTITLEMENT_FILE' => 'entitlement',
        ] as $name => $value) {
            $this->previousEnv[$name] = getenv($name);
            putenv($name.'='.$value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnv as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function testSignedWireRouteAppendsAndRejectsUnregisteredNames(): void
    {
        $app = new Application();
        $intentPrepared = false;
        $kms = $this->createMock(AuditSubjectEncryption::class);
        $kms->expects(self::once())->method('encrypt')->willReturnCallback(function () use (&$intentPrepared): array {
            self::assertSame(0, $this->transactionLevel);
            self::assertTrue($intentPrepared);

            return ['pii_diff_ciphertext' => 'bada55', 'pii_subject_key_id' => Fixture::ENTITY];
        });
        $intents = $this->createMock(AuditEncryptionIntents::class);
        $intents->expects(self::once())->method('prepare')->willReturnCallback(function () use (&$intentPrepared): void {
            self::assertSame(0, $this->transactionLevel);
            $intentPrepared = true;
        });
        $app->instance(AuditSubjectEncryption::class, $kms);
        $app->instance(AuditEncryptionIntents::class, $intents);
        $router = $this->router($app);
        file_put_contents($this->directory.'/entitlement', $this->grant('entitlement', [
            'account_id' => Fixture::ACCOUNT, 'incarnation' => self::INCARNATION, 'policy_epoch' => 1,
            'base_plan' => 'holding_enterprise', 'subject_encryption_opt_in' => true,
        ]));
        $wireKey = json_encode([
            'active' => 'test', 'keys' => ['test' => base64_encode(random_bytes(32))],
        ], JSON_THROW_ON_ERROR);
        file_put_contents($this->directory.'/feed.json', $wireKey);
        file_put_contents($this->directory.'/messenger.json', $wireKey);
        $cells = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];
        $headers = new WireHeaderConfig('FlexCrm', 'messenger', $cells, 'central');
        $protocol = new WireProtocol($headers, new MountedWireKeys(new FileSecrets($this->directory)));
        $operation = new WireOperation('feed.audit.events.record', 'POST', AppendAuditWireEndpoint::PATH);
        $wireClaims = $this->claims();
        unset($wireClaims['company_id'], $wireClaims['company_mode']);
        $wireClaims['issuer_cell'] = 'messenger';
        $wireClaims['scope_id'] = Fixture::COMPANY;
        $wireClaims['scope_mode'] = 'scoped';
        $identity = WireContext::fromClaims($wireClaims, $headers);
        $input = Fixture::input();
        unset($input['ip'], $input['user_agent']);
        $input += ['session_key' => 'test-session', 'channel' => 'web_session', 'pii_subject_id' => Fixture::ACTOR];

        $send = static function (array $record) use ($app, $protocol, $operation, $identity, $router): int {
            $wire = $protocol->request($operation, $identity, Fixture::ENTITY, Fixture::ENTITY,
                json_encode($record, JSON_THROW_ON_ERROR), 300, self::TRACE);
            $request = Request::create($operation->path, 'POST', content: $wire->body);
            $request->headers->add($wire->headers);
            $app->instance('request', $request);

            return $router->dispatch($request)->getStatusCode();
        };
        self::assertSame(422, $send(array_replace($input, ['entity_type' => 'alice'])));
        $missingSession = $input;
        unset($missingSession['session_key']);
        $wire = $protocol->request($operation, $identity, Fixture::ENTITY, Fixture::ENTITY,
            json_encode($missingSession, JSON_THROW_ON_ERROR), 300, self::TRACE);
        $missingSessionRequest = Request::create($operation->path, 'POST', content: $wire->body);
        $missingSessionRequest->headers->add($wire->headers);
        $app->instance('request', $missingSessionRequest);
        $missingSessionResponse = $router->dispatch($missingSessionRequest);
        self::assertSame(403, $missingSessionResponse->getStatusCode());
        $decodedError = json_decode((string) $missingSessionResponse->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('audit_session_denied', $decodedError['problem']['error_code'] ?? $decodedError['error_code'] ?? null);
        self::assertSame(200, $send($input));
        self::assertCount(1, $this->inserted);
        self::assertSame('messenger.message.updated', $this->inserted[0][6]);
        self::assertSame('bada55', $this->inserted[0][15]);
        self::assertStringNotContainsString('private@example.test', json_encode($this->inserted, JSON_THROW_ON_ERROR));
    }

    public function testRestRouteDeniesAnOldRoleProofAfterTheActiveRoleChanges(): void
    {
        $app = new Application();
        $router = $this->router($app);
        $token = $this->grant('access', [
            'context' => $this->claims(), 'visible_company_ids' => [Fixture::COMPANY],
            'permissions' => ['audit.log.view'], 'session_key' => 'test-session', 'channel' => 'web_session',
        ]);
        $request = static function () use ($app, $token): Request {
            $request = Request::create('/api/v1/audit/events', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
            $app->instance('request', $request);

            return $request;
        };

        self::assertSame(200, $router->dispatch($request())->getStatusCode());
        $this->activeRole = Fixture::ANOTHER_ROLE;
        try {
            $router->dispatch($request());
            self::fail('An old role proof was accepted.');
        } catch (HttpException $error) {
            self::assertSame(403, $error->getStatusCode());
        }
    }

    public function testRestProofAndExportRoutesSupportVoidEpochFenceAndDenyAfterRoleSwitch(): void
    {
        $this->voidEpochFence = true;
        $app = new Application();
        $row = (new AuditRedactor())->redact(Fixture::input(), Fixture::COMPANY, Fixture::ENTITY, ['type' => 'system'], null)
            + ['id' => Fixture::ENTITY, 'seq' => '1', 'tx_id' => '42', 'created_at' => '2026-06-02T00:00:00.000000Z'];
        $canonical = new JcsAuditCanonicalizer(new JcsCanonicalizer());
        $leafHex = bin2hex((new \FlexCrm\Modules\Audit\Domain\AuditCanonicalRow($canonical))->leaf($row));
        $row['leaf_hash'] = $leafHex;
        $prev = str_repeat('0', 64);
        $proof = [
            'account_id' => Fixture::ACCOUNT, 'partition_name' => 'sys_audit_log_2026_06',
            'tx_id_min' => '42', 'tx_id_max' => '42', 'seq_min' => '1', 'seq_max' => '1',
            'leaf_count' => 1, 'merkle_root' => $leafHex, 'prev_chain_hash' => $prev,
            'chain_hash' => hash('sha256', hex2bin($prev).hex2bin($leafHex)),
            'leaf_index' => 0, 'inclusion_path' => [], 'signing_key_id' => 'test-key',
            'ed25519_signature' => bin2hex(str_repeat("\x01", 64)),
        ];

        $log = $this->createStub(AuditLogRepository::class);
        $log->method('event')->willReturn($row);
        $log->method('export')->willReturn(['snapshot_xmin' => '43', 'events' => [$row]]);
        $seals = $this->createStub(AuditSeals::class);
        $seals->method('proof')->willReturn($proof);
        $signer = $this->createStub(AuditSigner::class);
        $signer->method('verify')->willReturn(true);

        $router = $this->router($app);
        $app->instance(AuditLogRepository::class, $log);
        $app->instance(AuditSeals::class, $seals);
        $app->instance(AuditSigner::class, $signer);

        $token = $this->grant('access', [
            'context' => $this->claims(), 'visible_company_ids' => [Fixture::COMPANY],
            'permissions' => ['audit.log.view'], 'session_key' => 'test-session', 'channel' => 'web_session',
        ]);
        $dispatch = static function (string $method, string $path, string $bearer) use ($app, $router): int {
            $request = Request::create($path, $method, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$bearer]);
            $app->instance('request', $request);

            return $router->dispatch($request)->getStatusCode();
        };

        self::assertSame(200, $dispatch('GET', '/api/v1/audit/events/'.Fixture::ENTITY.'/proof', $token));
        self::assertSame(200, $dispatch('POST', '/api/v1/audit/exports', $token));

        $this->activeRole = Fixture::ANOTHER_ROLE;
        foreach ([
            ['GET', '/api/v1/audit/events/'.Fixture::ENTITY.'/proof'],
            ['POST', '/api/v1/audit/exports'],
        ] as [$m, $p]) {
            try {
                $dispatch($m, $p, $token);
                self::fail("Expected 403 after role switch on {$m} {$p}.");
            } catch (HttpException $error) {
                self::assertSame(403, $error->getStatusCode());
            }
        }

        $this->activeRole = Fixture::ROLE;
        $noViewToken = $this->grant('access', [
            'context' => $this->claims(), 'visible_company_ids' => [Fixture::COMPANY],
            'permissions' => ['crm.deal.view'], 'session_key' => 'test-session', 'channel' => 'web_session',
        ]);
        foreach ([
            ['GET', '/api/v1/audit/events/'.Fixture::ENTITY.'/proof', $noViewToken],
            ['POST', '/api/v1/audit/exports', $noViewToken],
        ] as [$m, $p, $t]) {
            try {
                $dispatch($m, $p, $t);
                self::fail("Expected 403 for unpermitted token on {$m} {$p}.");
            } catch (HttpException $error) {
                self::assertSame(403, $error->getStatusCode());
            }
        }
    }

    public function testWorkerScheduleIncludesObserveTransportCommand(): void
    {
        $previous = getenv('AUDIT_PROCESS');
        $previousContainer = Container::getInstance();
        putenv('AUDIT_PROCESS=worker');
        try {
            $app = new Application();
            $app->instance(EventMutex::class, $this->createStub(EventMutex::class));
            $app->instance(SchedulingMutex::class, $this->createStub(SchedulingMutex::class));
            Container::setInstance($app);
            $schedule = new Schedule();
            AuditMaintenanceCommands::schedule($schedule);
            $commands = array_map(static fn ($event): string => $event->command ?? '', $schedule->events());
            self::assertNotEmpty(array_filter($commands, static fn (string $c): bool => str_contains($c, 'audit:outbox:consume')));
            self::assertNotEmpty(array_filter($commands, static fn (string $c): bool => str_contains($c, 'audit:transport:observe')));
        } finally {
            Container::setInstance($previousContainer);
            putenv($previous === false ? 'AUDIT_PROCESS' : 'AUDIT_PROCESS='.$previous);
        }
    }

    private function router(Application $app): Router
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturnCallback(fn () => $this->transactionLevel);
        $db->method('beginTransaction')->willReturnCallback(function (): void { ++$this->transactionLevel; });
        $db->method('commit')->willReturnCallback(function (): void { --$this->transactionLevel; });
        $db->method('rollBack')->willReturnCallback(function (): void { --$this->transactionLevel; });
        $db->method('statement')->willReturn(true);
        $db->method('scalar')->willReturn(true);
        $db->method('selectOne')->willReturnCallback(fn (string $sql, array $bindings): ?object => match (true) {
            str_contains($sql, 'binding_ok'), str_contains($sql, 'pg_backend_pid') => (object) ['binding_ok' => true, 'backend_pid' => 1],
            str_contains($sql, 'verify_epoch_fence_v1') => $this->voidEpochFence
                ? (object) ['is_current' => $bindings[3] === $this->activeRole ? '' : false]
                : (object) ['is_current' => $bindings[3] === $this->activeRole],
            str_contains($sql, 'pg_try_advisory_xact_lock') => (object) ['acquired' => true],
            str_contains($sql, 'SELECT uuidv7()') => (object) [
                'id' => Fixture::ANOTHER_ROLE, 'tx_id' => '42', 'seq' => '1', 'created_at' => '2026-06-02T00:00:00.000000Z',
            ],
            str_contains($sql, 'RETURNING WITH') => (object) ['inserted' => true],
            default => null,
        });
        $db->method('select')->willReturn([]);
        $db->method('insert')->willReturnCallback(function (string $sql, array $bindings): bool {
            if (str_contains($sql, 'INSERT INTO audit.sys_audit_log')) {
                $this->inserted[] = $bindings;
            }

            return true;
        });
        $app->instance('config', new \Illuminate\Config\Repository([]));
        $app->instance(\FlexChassis\Outbox\Contracts\DirtySetSignalInterface::class, $this->createStub(\FlexChassis\Outbox\Contracts\DirtySetSignalInterface::class));
        $app->instance('db.connection', $db);
        $app->instance('db', new class($db) {
            public function __construct(private ConnectionInterface $db) {}

            public function connection(): ConnectionInterface
            {
                return $this->db;
            }
        });
        $app->instance(AuditSigner::class, $this->createStub(AuditSigner::class));
        (new EventsAuditServiceProvider($app))->register();
        $router = new Router(new Dispatcher($app), $app);
        $router->middlewareGroup('api', []);
        AuditRoutes::register($router);
        $urls = new UrlGenerator($router->getRoutes(), Request::create('/'));
        $app->instance(ResponseFactoryContract::class, new ResponseFactory($this->createStub(ViewFactory::class), new Redirector($urls)));

        return $router;
    }

    private function claims(): array
    {
        return [
            'account_id' => Fixture::ACCOUNT, 'incarnation' => self::INCARNATION, 'company_id' => Fixture::COMPANY,
            'company_mode' => 'scoped', 'actor_id' => Fixture::ACTOR, 'active_role_id' => Fixture::ROLE, 'active_role_slug' => 'admin',
            'role_revision' => 1, 'policy_epoch' => 1, 'access_epoch' => 1, 'org_epoch' => 1, 'issuer_cell' => 'feed',
            'audience_cell' => 'feed', 'issued_at_unix_ms' => 0, 'nonce' => str_repeat('0', 16), 'hop_count' => 0,
        ];
    }

    private function grant(string $purpose, array $claims): string
    {
        $keys = sodium_crypto_sign_keypair();
        file_put_contents($this->directory.'/'.$purpose.'-verification.json', json_encode([
            'keys' => ['test' => base64_encode(sodium_crypto_sign_publickey($keys))],
        ], JSON_THROW_ON_ERROR));
        $jcs = new JcsCanonicalizer();
        $encode = static fn (array $data): string => sodium_bin2base64(
            $jcs->canonicalize(json_encode($data, JSON_THROW_ON_ERROR), zeroFloat: true), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
        );
        $token = $encode(['alg' => 'EdDSA', 'kid' => 'test', 'typ' => 'flexcrm-audit-'.$purpose.'+jwt'])
            .'.'.$encode($claims + ['aud' => 'comms-audit', 'iat' => time(), 'exp' => time() + 30]);

        return $token.'.'.sodium_bin2base64(sodium_crypto_sign_detached($token, sodium_crypto_sign_secretkey($keys)),
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }
}
