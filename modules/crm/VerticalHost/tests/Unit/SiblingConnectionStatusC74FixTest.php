<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusContextResolver;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusProjection;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use FlexCrm\Modules\VerticalHost\Infrastructure\Persistence\PgInstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Infrastructure\Persistence\PgSiblingConnectionStatusProjection;
use FlexCrm\Modules\VerticalHost\Presentation\Http\Controllers\SiblingConnectionStatusController;
use FlexCrm\Modules\VerticalHost\Presentation\Http\Requests\VerticalRequest;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * C74-BLK-01 / C74-BLK-02 / C74-BLK-03 regression tests:
 * - ProxymaSiblingGateway::fetchConnectionStatus() (S02, S03, S04, 422 requisites, 503 unavailable)
 * - PgSiblingConnectionStatusProjection SQL contract & fail-closed decoding
 * - SiblingConnectionStatusController::show() & diagnostics() end-to-end orchestration
 * - Additive PG migration 2026_12_27_000900_create_sibling_connection_status_projection.php static invariants
 *
 * Note: Database and HTTP transport are mocked solely in this isolated unit test; production code
 * contains zero stubs and routes through real PG functions and Proxyma transport.
 */
final class SiblingConnectionStatusC74FixTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string USER_ID = '01960000-0000-7000-8000-000000000777';
    private const string ROLE_ID = '01960000-0000-7000-8000-000000000333';
    private const string INSTALL_ID = 'inst_01J00000000000000000000001';
    private const string ORG_A = 'org_01J00000000000000000000001';
    private const string ORG_B = 'org_01J00000000000000000000002';
    private const string OWNER_CONTACT = 'owner-ops@example.invalid';

    #[Test]
    public function gatewayFetchConnectionStatusEnforcesS02S03S04AndRequisite422And503Unavailable(): void
    {
        $capturedRequest = null;
        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $gateway = new ProxymaSiblingGateway(
            transport: static function (array $req) use (&$capturedRequest, $nowUtc): array {
                $capturedRequest = $req;

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'reachable' => true,
                        'observed_at' => $nowUtc->format('Y-m-d\TH:i:s\Z'),
                        'installation_id' => self::INSTALL_ID,
                        'org_id' => self::ORG_A,
                        'mapping_version' => 'm3',
                        'assignment_epoch' => 8,
                        'last_reconciliation_position' => 12,
                        'has_unknown_o4' => true,
                        'unfinished_intent_count' => 1,
                        'q4_verified' => false,
                        'warnings' => ['unfinished_intent_o4_unknown'],
                    ], JSON_THROW_ON_ERROR),
                ];
            },
            webhookSigningSecret: 'test-secret',
        );

        $authorized = [
            'org_id' => self::ORG_A,
            'installation_id' => self::INSTALL_ID,
            'mapping_version' => 'm3',
            'assignment_epoch' => 8,
        ];

        $nowNs = hrtime(true);
        $res = $gateway->fetchConnectionStatus(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            authorized: $authorized,
            deadlineMonotonicNs: $nowNs + 2_000_000_000,
            nowMonotonicNs: $nowNs,
        );

        self::assertIsArray($capturedRequest);
        self::assertSame('GET', $capturedRequest['method']);
        self::assertStringStartsWith('/federated/v1/connection/status?', $capturedRequest['path']);
        self::assertStringContainsString('action=check_connection', $capturedRequest['path']);
        self::assertStringContainsString('expected_org_id='.self::ORG_A, $capturedRequest['path']);
        self::assertSame('aifina_mtls_sibling', $capturedRequest['headers']['X-Proxyma-Profile']);
        self::assertSame('mtls_hmac_proxyma', $capturedRequest['headers']['X-Proxyma-Auth-Strategy']);
        self::assertSame('certified_ru_processor_dpa', $capturedRequest['headers']['X-Proxyma-Pii-Policy']);
        self::assertTrue($res['has_unknown_o4']);

        // S04: refuses inside open DB transaction.
        $txDb = $this->createMock(ConnectionInterface::class);
        $txDb->method('transactionLevel')->willReturn(1);
        $txGateway = new ProxymaSiblingGateway(
            transport: static fn (): array => ['status' => 200, 'body' => []],
            webhookSigningSecret: 'test-secret',
            db: $txDb,
        );
        try {
            $_ = $txGateway->fetchConnectionStatus(self::ACCOUNT_ID, self::COMPANY_A, $authorized, $nowNs + 2_000_000_000, $nowNs);
            self::fail('Expected S04 violation inside open transaction.');
        } catch (DomainProblem $problem) {
            self::assertSame(500, $problem->httpStatus());
            self::assertSame('vertical_host.external_io_inside_tx_forbidden', $problem->errorCode);
        }

        // S03: refuses expired deadline.
        try {
            $_ = $gateway->fetchConnectionStatus(self::ACCOUNT_ID, self::COMPANY_A, $authorized, $nowNs + 10_000_000, $nowNs);
            self::fail('Expected S03 deadline exceeded.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('wire.deadline_exceeded', $problem->errorCode);
        }

        // S02: refuses duplicate JSON keys.
        $dupGateway = new ProxymaSiblingGateway(
            transport: static fn (): array => ['status' => 200, 'body' => '{"reachable":true,"reachable":false}'],
            webhookSigningSecret: 'test-secret',
        );
        try {
            $_ = $dupGateway->fetchConnectionStatus(self::ACCOUNT_ID, self::COMPANY_A, $authorized, $nowNs + 2_000_000_000, $nowNs);
            self::fail('Expected 422 on duplicate JSON keys.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('aifina.connection_status_contract_invalid', $problem->errorCode);
        }

        // DEV-C74-02: refuses forbidden requisite field with 422.
        $leakyGateway = new ProxymaSiblingGateway(
            transport: static fn (): array => ['status' => 200, 'body' => ['reachable' => true, 'org_id' => self::ORG_A, 'inn' => '7701234567']],
            webhookSigningSecret: 'test-secret',
        );
        try {
            $_ = $leakyGateway->fetchConnectionStatus(self::ACCOUNT_ID, self::COMPANY_A, $authorized, $nowNs + 2_000_000_000, $nowNs);
            self::fail('Expected 422 on forbidden requisite key inn.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('aifina.connection_status_payload_unsafe', $problem->errorCode);
        }

        // 503 maps to unreachable preserving pair.
        $downGateway = new ProxymaSiblingGateway(
            transport: static fn (): array => ['status' => 503, 'body' => ['error_code' => 'upstream_maintenance']],
            webhookSigningSecret: 'test-secret',
        );
        $downRes = $downGateway->fetchConnectionStatus(self::ACCOUNT_ID, self::COMPANY_A, $authorized, $nowNs + 2_000_000_000, $nowNs);
        self::assertFalse($downRes['reachable']);
        self::assertSame('upstream_maintenance', $downRes['error_code']);

        // 403 maps to DomainProblem(403).
        $deniedGateway = new ProxymaSiblingGateway(
            transport: static fn (): array => ['status' => 403, 'body' => ['error_code' => 'aifina.connection_status_access_denied', 'detail' => 'denied']],
            webhookSigningSecret: 'test-secret',
        );
        try {
            $_ = $deniedGateway->fetchConnectionStatus(self::ACCOUNT_ID, self::COMPANY_A, $authorized, $nowNs + 2_000_000_000, $nowNs);
            self::fail('Expected 403 DomainProblem.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.connection_status_access_denied', $problem->errorCode);
            self::assertSame(0, $problem->context['effects_created']);
        }
    }

    #[Test]
    public function pgProjectionCallsSiblingConnectionStatusV1AndFailsClosedOnMissingRow(): void
    {
        $appRow = (object) [
            'id' => '01960000-0000-7000-8000-00000000c74f',
            'account_id' => self::ACCOUNT_ID,
            'app_code' => AiFinaFederatedModule::APP_CODE,
            'slug' => AiFinaFederatedModule::APP_SLUG,
            'delivery_tier' => AiFinaFederatedModule::DELIVERY_TIER,
            'trust_tier' => AiFinaFederatedModule::TRUST_TIER,
            'tariff_slot' => AiFinaFederatedModule::TARIFF_SLOT,
            'companion_external_slot' => null,
            'lifecycle_state' => 'active',
            'installed_version' => '2.4.0',
            'seed_checksum_sha256' => str_repeat('a', 64),
            'service_principal_id' => null,
            'offboard_archive_s3_uri' => null,
            'purge_eligible_after' => null,
            'manifest_snapshot' => json_encode((new AiFinaFederatedModule())->readManifestJson(), JSON_THROW_ON_ERROR),
            'installed_by' => self::USER_ID,
            'installed_at' => '2026-12-27T09:00:00Z',
            'updated_at' => '2026-12-27T09:00:00Z',
        ];

        $snapshotJson = json_encode([
            'view' => 'sibling.connection.status',
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'pair_bindings' => [$this->validBinding()],
            'sync_intents' => [],
            'local_reconciliation_position' => [
                'cursor_seq' => 12,
                'status' => 'matched_zero_drift',
                'executed_at' => '2026-12-27T10:00:00Z',
                'diff_gross_minor' => 0,
            ],
            'has_unknown_o4' => true,
            'unfinished_intent_count' => 1,
            'q4_verified' => false,
            'warnings' => ['unknown_o4_outcome'],
        ], JSON_THROW_ON_ERROR);

        $seenSql = [];
        $db = $this->createMock(Connection::class);
        $db->method('selectOne')->willReturnCallback(static function (string $sql, array $bindings) use (&$seenSql, $appRow, $snapshotJson): mixed {
            $seenSql[] = [$sql, $bindings];
            if (str_contains($sql, 'FROM mod.installed_apps')) {
                return $appRow;
            }
            if (str_contains($sql, 'integration.aifina_sibling_connection_status_v1')) {
                return (object) ['snapshot' => $snapshotJson];
            }

            return null;
        });

        $projection = new PgSiblingConnectionStatusProjection($this->makeScopedPort($db));
        $loaded = $projection->load(self::ACCOUNT_ID, self::COMPANY_A);

        self::assertCount(2, $seenSql);
        self::assertStringContainsString('integration.aifina_sibling_connection_status_v1(?::uuid, ?::uuid)', $seenSql[1][0]);
        self::assertSame([self::ACCOUNT_ID, self::COMPANY_A], $seenSql[1][1]);
        self::assertInstanceOf(InstalledApp::class, $loaded['app']);
        self::assertTrue($loaded['has_unknown_o4']);
        self::assertSame(1, $loaded['unfinished_intent_count']);
        self::assertFalse($loaded['q4_verified']);
        self::assertSame(['unknown_o4_outcome'], $loaded['warnings']);

        // Missing snapshot row fails closed (503).
        $emptyDb = $this->createMock(Connection::class);
        $emptyDb->method('selectOne')->willReturn(null);
        $emptyProj = new PgSiblingConnectionStatusProjection($this->makeScopedPort($emptyDb));
        try {
            $_ = $emptyProj->load(self::ACCOUNT_ID, self::COMPANY_A);
            self::fail('Expected 503 when projection returns null.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame('aifina.connection_projection_unavailable', $problem->errorCode);
        }
    }

    #[Test]
    public function controllerShowClosesDbTxBeforeGatewayFetchPropagatesSourceO4AndHandlesRevocationAndDiagnostics(): void
    {
        $app = $this->makeInstalledApp();
        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $dbActive = false;
        $dbActiveDuringTransport = null;
        $dbRuns = 0;

        $dbPort = new class($dbActive, $dbRuns) implements ScopedDatabasePort {
            public function __construct(
                public bool &$active,
                public int &$runs,
            ) {}

            public function run(callable $fn): mixed
            {
                ++$this->runs;
                $this->active = true;
                try {
                    return $fn();
                } finally {
                    $this->active = false;
                }
            }

            public function isActive(): bool
            {
                return $this->active;
            }

            public function scope(): ScopeContext
            {
                throw new RuntimeException('Not used in controller read path.');
            }

            public function connection(): Connection
            {
                throw new RuntimeException('Not used in controller unit test.');
            }
        };

        $projectionData = [
            'app' => $app,
            'pair_bindings' => [$this->validBinding()],
            'sync_intents' => [],
            'local_reconciliation_position' => [
                'cursor_seq' => 12,
                'status' => 'matched_zero_drift',
                'executed_at' => $nowUtc->format('Y-m-d\TH:i:s\Z'),
                'diff_gross_minor' => 0,
            ],
            'has_unknown_o4' => false,
            'unfinished_intent_count' => 0,
            'q4_verified' => true,
            'warnings' => [],
        ];

        $projection = new class($projectionData) implements SiblingConnectionStatusProjection {
            /** @param array<string, mixed> $data */
            public function __construct(private array $data) {}

            public function load(string $accountId, string $companyId): array
            {
                return $this->data;
            }
        };

        $resolvedState = [
            'context' => $this->makeContext(roleEpoch: 7, appSeatEpoch: 3),
            'actor_roles' => ['crm.installation_admin'],
            'seat_snapshot' => [
                'pool_id' => 'pool_01J00000000000000000000001',
                'owner_matches' => true,
                'consistent' => true,
                'active_count' => 1,
                'expires_at' => '2027-01-31T00:00:00Z',
            ],
            'seat_pool_metadata' => [
                'status' => 'no_seat_assigned',
                'assignedSeatPresent' => false,
                'poolConsistent' => true,
            ],
            'owner_decision' => [
                'status' => 'confirmed',
                'ownerContact' => self::OWNER_CONTACT,
                'decidedAtUtc' => '2026-12-27T09:00:00Z',
            ],
            'permissions_version' => 'rv_7',
            'f1_read_only_profile' => false,
            'adapter_version' => 'v1',
            'ui_schema_version' => 'aifina.ui/v2',
            'transport_version' => 'v1',
            'enabled_placement_codes' => ['aifina_settings_panel'],
            'enabled_company_ids' => [],
            'disabled_placements_by_company' => [],
            'environment' => 'cloud',
            'owner_contact' => self::OWNER_CONTACT,
        ];

        $resolver = new class($resolvedState) implements SiblingConnectionStatusContextResolver {
            /** @param array<string, mixed>|null $state */
            public function __construct(public ?array $state) {}

            public function resolve(AccessProof $proof): ?array
            {
                return $this->state;
            }
        };

        $gateway = new ProxymaSiblingGateway(
            transport: static function () use (&$dbActive, &$dbActiveDuringTransport, $nowUtc): array {
                $dbActiveDuringTransport = $dbActive;

                return [
                    'status' => 200,
                    'body' => [
                        'reachable' => true,
                        'observed_at' => $nowUtc->format('Y-m-d\TH:i:s\Z'),
                        'installation_id' => self::INSTALL_ID,
                        'org_id' => self::ORG_A,
                        'mapping_version' => 'm3',
                        'assignment_epoch' => 8,
                        'last_reconciliation_position' => 12,
                        'has_unknown_o4' => true,
                        'unfinished_intent_count' => 1,
                        'q4_verified' => false,
                        'warnings' => ['unfinished_intent_o4_unknown'],
                    ],
                ];
            },
            webhookSigningSecret: 'test-secret',
        );

        /** @var VerticalRequest $admission */
        $admission = (new ReflectionClass(VerticalRequest::class))->newInstanceWithoutConstructor();
        $controller = new SiblingConnectionStatusController(
            database: $dbPort,
            admission: $admission,
            projection: $projection,
            contextResolver: $resolver,
            gateway: $gateway,
        );

        $req = Request::create('/federated/v1/connection/status', 'GET', ['action' => 'check_connection']);
        $req->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof());

        $response = $controller->show($req);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertFalse($dbActiveDuringTransport, 'S04: DB transaction must be closed before Proxyma fetch.');
        self::assertSame(2, $dbRuns, 'Must execute pre-flight and post-flight DB projection reads.');

        /** @var array<string, mixed> $body */
        $body = $response->getData(true);
        self::assertSame('warning', $body['overall_status']);
        self::assertContains('unknown_o4_outcome', $body['warnings']);
        self::assertTrue($body['intents']['source_has_unknown_o4']);
        self::assertSame(0, $body['effects_created']);

        // Validate against canonical schema.
        $schemaRaw = file_get_contents(dirname(__DIR__, 5).'/contracts/crm/aifina/connection-status.v1.schema.json');
        self::assertIsString($schemaRaw);
        $canonicalizer = new JcsCanonicalizer();
        self::assertNotSame('', $canonicalizer->canonicalize((string) $response->getContent(), true));
        $valid = (new Validator())->validate(
            json_decode((string) $response->getContent(), false, 64, JSON_THROW_ON_ERROR),
            json_decode($schemaRaw, false, 64, JSON_THROW_ON_ERROR),
        );
        self::assertTrue($valid->isValid());

        // Rebind attempt -> 403.
        $rebindReq = Request::create('/federated/v1/connection/status', 'GET', ['target_org_id' => self::ORG_B]);
        $rebindReq->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof());
        try {
            $_ = $controller->show($rebindReq);
            self::fail('Expected 403 rebind refusal.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.connection_rebind_forbidden', $problem->errorCode);
        }

        // Diagnostics endpoint -> 200 without financials.
        $diagReq = Request::create('/api/v1/admin/installations/aifina/diagnostics', 'GET');
        $diagReq->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof());
        $diagResp = $controller->diagnostics($diagReq);
        self::assertSame(200, $diagResp->getStatusCode());
        /** @var array<string, mixed> $diagBody */
        $diagBody = $diagResp->getData(true);
        self::assertSame('installation_diagnostics', $diagBody['kind']);
        self::assertFalse($diagBody['containsFinancialData']);
        self::assertSame(0, $diagBody['effectsCount']);

        // Diagnostics payment_status query -> 403.
        $payReq = Request::create('/api/v1/admin/installations/aifina/diagnostics', 'GET', ['operation' => 'payment_status']);
        $payReq->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof());
        $payResp = $controller->diagnostics($payReq);
        self::assertSame(403, $payResp->getStatusCode());

        // Revoked resolver mid-run (null) -> 403 fail closed.
        $resolver->state = null;
        try {
            $_ = $controller->show($req);
            self::fail('Expected 403 when context resolver returns null.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.connection_status_access_denied', $problem->errorCode);
        }
    }

    #[Test]
    public function migrationEnforcesS07S08RlsAndExcludesSecretsAndRequisites(): void
    {
        $root = dirname(__DIR__, 5);
        $migrationPath = $root.'/apps/crm/database/migrations/integration/2026_12_27_000900_create_sibling_connection_status_projection.php';
        self::assertFileExists($migrationPath);
        $sql = file_get_contents($migrationPath);
        self::assertIsString($sql);

        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $sql);
        self::assertStringContainsString('FORCE ROW LEVEL SECURITY', $sql);
        self::assertStringContainsString('SECURITY DEFINER', $sql);
        self::assertStringContainsString('SET search_path = pg_catalog, integration, pg_temp', $sql);
        self::assertStringContainsString('integration.aifina_sibling_connection_status_v1', $sql);
        self::assertStringContainsString("ERRCODE = '42501'", $sql);
        self::assertStringContainsString('REVOKE ALL ON integration.sibling_connection_bindings FROM PUBLIC', $sql);
        self::assertStringContainsString('GRANT EXECUTE ON FUNCTION integration.aifina_sibling_connection_status_v1(uuid, uuid)', $sql);

        // Must never select sensitive columns or requisites in the projection JSON.
        self::assertStringNotContainsString('s.payload_jcs', $sql);
        self::assertStringNotContainsString('s.idempotency_key', $sql);
        self::assertStringNotContainsString("'inn'", $sql);
        self::assertStringNotContainsString("'kpp'", $sql);
        self::assertStringNotContainsString("'ogrn'", $sql);
        self::assertStringNotContainsString("'iban'", $sql);
        self::assertStringNotContainsString("'bik'", $sql);
        self::assertStringNotContainsString("'account_number'", $sql);
    }

    /**
     * @return array<string, mixed>
     */
    private function validBinding(): array
    {
        return [
            'company_id' => self::COMPANY_A,
            'installation_id' => self::INSTALL_ID,
            'org_id' => self::ORG_A,
            'environment' => 'cloud',
            'mapping_version' => 'm3',
            'mapping_confirmed' => true,
            'assignment_epoch' => 8,
            'owner_decision_confirmed' => true,
            'owner_contact' => self::OWNER_CONTACT,
        ];
    }

    private function makeInstalledApp(): InstalledApp
    {
        $now = new DateTimeImmutable('2026-12-27T09:00:00Z', new DateTimeZone('UTC'));

        return new InstalledApp(
            id: '01960000-0000-7000-8000-00000000c74f',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString(AiFinaFederatedModule::APP_CODE),
            slug: AiFinaFederatedModule::APP_SLUG,
            deliveryTier: AiFinaFederatedModule::DELIVERY_TIER,
            trustTier: AiFinaFederatedModule::TRUST_TIER,
            tariffSlot: AiFinaFederatedModule::TARIFF_SLOT,
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.4.0',
            seedChecksumSha256: str_repeat('a', 64),
            manifestSnapshot: (new AiFinaFederatedModule())->readManifestJson(),
            installedBy: self::USER_ID,
            installedAt: $now,
            updatedAt: $now,
        );
    }

    private function makeContext(int $roleEpoch, int $appSeatEpoch): PlacementMatchContext
    {
        return new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_A,
            slot: 'settings.module.panel',
            entityRef: null,
            roleEpoch: $roleEpoch,
            appSeatEpoch: $appSeatEpoch,
            activeCapabilities: ['aifina.settings.manage', 'crm.installations.diagnose'],
            assignedAppSlots: ['app:accounting'],
            entitledTariffSlots: ['app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
            isAccountOwner: false,
        );
    }

    private function makeProof(): AccessProof
    {
        return new class implements AccessProof {
            public function allows(string $capability): bool
            {
                return true;
            }

            public function accountId(): string
            {
                return '01960000-0000-7000-8000-000000000042';
            }

            public function companyId(): string
            {
                return '01960000-0000-7000-8000-000000000201';
            }

            public function actorId(): string
            {
                return '01960000-0000-7000-8000-000000000777';
            }

            public function roleId(): string
            {
                return '01960000-0000-7000-8000-000000000333';
            }

            public function principalType(): string
            {
                return 'spa';
            }

            public function principalId(): string
            {
                return '01960000-0000-7000-8000-000000000777';
            }

            public function accessEpoch(): int
            {
                return 7;
            }

            public function policyEpoch(): int
            {
                return 7;
            }

            public function orgEpoch(): int
            {
                return 1;
            }

            public function effectivePermissions(): array
            {
                return ['aifina.settings.manage', 'crm.installations.diagnose'];
            }

            public function tokenAbilities(): array
            {
                return [];
            }

            public function sessionEpoch(): int
            {
                return 1;
            }

            public function roleRevision(): int
            {
                return 7;
            }

            public function sessionKey(): ?string
            {
                return null;
            }

            public function assignableRoleIds(): array
            {
                return [];
            }
        };
    }

    private function makeScopedPort(Connection $db): ScopedDatabasePort
    {
        return new readonly class($db) implements ScopedDatabasePort {
            public function __construct(private Connection $db) {}

            public function run(callable $fn): mixed
            {
                return $fn();
            }

            public function isActive(): bool
            {
                return true;
            }

            public function scope(): ScopeContext
            {
                throw new RuntimeException('Not used in projection unit test.');
            }

            public function connection(): Connection
            {
                return $this->db;
            }
        };
    }
}
