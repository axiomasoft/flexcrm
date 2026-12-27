<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusContextResolver;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusProjection;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaCurlTransport;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\RuntimeSiblingConnectionStatusContextResolver;
use FlexCrm\Modules\VerticalHost\Infrastructure\Persistence\PgSiblingConnectionStatusProjection;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalHostServiceProvider;
use FlexCrm\Modules\VerticalHost\Presentation\Http\Controllers\SiblingConnectionStatusController;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * Targeted tests verifying C74-FIX-BLK-01 and C74-FIX-BLK-02:
 * - `VerticalHostServiceProvider` resolves `SiblingConnectionStatusController` and all dependencies
 *   from a real Laravel container without stubs or `BindingResolutionException`.
 * - `PgSiblingConnectionStatusProjection::load()` resolves the active tenant connection dynamically
 *   from `ScopedDatabasePort::connection()` on every call (`S08`), never caching a singleton connection.
 * - `RuntimeSiblingConnectionStatusContextResolver` enforces fail-closed scope/seat/entitlement checks,
 *   zero owner bypass, and `S04` (`TariffGatePort` strictly outside DB transactions).
 * - `ProxymaCurlTransport` fails closed when unconfigured or given non-HTTPS/invalid URLs/paths.
 * - `ProxymaSiblingGateway` enforces `S04` dynamically against `ScopedDatabasePort::isActive()`.
 */
final class SiblingConnectionStatusDiAndScopingTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string ACCOUNT_B = '01960000-0000-7000-8000-000000000099';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string COMPANY_B = '01960000-0000-7000-8000-000000000202';
    private const string USER_ID = '01960000-0000-7000-8000-000000000777';
    private const string ROLE_ID = '01960000-0000-7000-8000-000000000333';
    private const string INSTALL_ID = 'inst_01J00000000000000000000001';
    private const string ORG_A = 'org_01J00000000000000000000001';
    private const string OWNER_CONTACT = 'owner-ops@example.invalid';

    #[Test]
    public function verticalHostServiceProviderResolvesControllerAndDependenciesWithoutStubs(): void
    {
        $app = new Application(dirname(__DIR__, 5).'/apps/crm');
        $app->instance('config', new ConfigRepository([
            'packman' => [
                'schema' => ['auto_load_migrations' => false, 'ddl_mode' => 'schema_set_managed'],
                'modules' => ['ddl_mode' => 'schema_set_managed'],
            ],
            'verticals' => [
                'ddl_mode' => 'schema_set_managed',
                'manifests' => [],
                'reserved' => [],
                'aifina' => [
                    'f1_read_only_profile' => false,
                    'environment' => 'cloud',
                    'owner_contact' => self::OWNER_CONTACT,
                    'proxyma' => [
                        'base_url' => '',
                        'webhook_signing_secret' => '',
                    ],
                ],
            ],
        ]));

        $dbPort = $this->makeMutableScopedPort($this->createMock(Connection::class));
        $app->instance(ScopedDatabasePort::class, $dbPort);
        /** @var WireProtocol $wire */
        $wire = (new ReflectionClass(WireProtocol::class))->newInstanceWithoutConstructor();
        $app->instance(WireProtocol::class, $wire);

        (new VerticalHostServiceProvider($app))->register();

        $projection = $app->make(SiblingConnectionStatusProjection::class);
        $resolver = $app->make(SiblingConnectionStatusContextResolver::class);
        $gateway = $app->make(ProxymaSiblingGateway::class);
        $controller = $app->make(SiblingConnectionStatusController::class);

        self::assertInstanceOf(PgSiblingConnectionStatusProjection::class, $projection);
        self::assertInstanceOf(RuntimeSiblingConnectionStatusContextResolver::class, $resolver);
        self::assertInstanceOf(ProxymaSiblingGateway::class, $gateway);
        self::assertInstanceOf(SiblingConnectionStatusController::class, $controller);

        // Unconfigured Proxyma transport fails closed with reachable=false (never fabricates 200 OK).
        $nowNs = hrtime(true);
        $status = $gateway->fetchConnectionStatus(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            authorized: [
                'org_id' => self::ORG_A,
                'installation_id' => self::INSTALL_ID,
                'mapping_version' => 'm3',
                'assignment_epoch' => 8,
            ],
            deadlineMonotonicNs: $nowNs + 5_000_000_000,
            nowMonotonicNs: $nowNs,
        );
        self::assertFalse($status['reachable']);
        self::assertSame('proxyma.unconfigured', $status['error_code']);

        // Dynamic S04 check: gateway refuses to execute while ScopedDatabasePort is active.
        $activeDbPort = $this->makeMutableScopedPort($this->createMock(Connection::class), active: true);
        $app->forgetScopedInstances();
        $app->instance(ScopedDatabasePort::class, $activeDbPort);
        $txGateway = $app->make(ProxymaSiblingGateway::class);
        try {
            $_ = $txGateway->fetchConnectionStatus(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_A,
                authorized: ['org_id' => self::ORG_A, 'installation_id' => self::INSTALL_ID, 'mapping_version' => 'm3', 'assignment_epoch' => 8],
                deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
                nowMonotonicNs: hrtime(true),
            );
            self::fail('Expected S04 DomainProblem when ScopedDatabasePort is active.');
        } catch (DomainProblem $problem) {
            self::assertSame('vertical_host.external_io_inside_tx_forbidden', $problem->errorCode);
            self::assertSame(500, $problem->httpStatus());
        }
    }

    #[Test]
    public function projectionReadsFromActiveScopedConnectionOnEveryCallAcrossTenants(): void
    {
        $connAHits = 0;
        $connBHits = 0;
        $connA = $this->makeSnapshotConnection(self::ACCOUNT_ID, self::COMPANY_A, 'inst_a', $connAHits);
        $connB = $this->makeSnapshotConnection(self::ACCOUNT_B, self::COMPANY_B, 'inst_b', $connBHits);

        $connectionCalls = 0;
        $currentConn = $connA;
        $port = new class($currentConn, $connectionCalls) implements ScopedDatabasePort {
            public function __construct(
                public Connection &$current,
                public int &$connectionCalls,
            ) {}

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
                throw new RuntimeException('Not used in tenant connection swap test.');
            }

            public function connection(): Connection
            {
                ++$this->connectionCalls;

                return $this->current;
            }
        };

        $projection = new PgSiblingConnectionStatusProjection($port);

        $first = $projection->load(self::ACCOUNT_ID, self::COMPANY_A);
        self::assertSame(1, $connectionCalls);
        self::assertSame(2, $connAHits);
        self::assertSame(0, $connBHits);
        self::assertSame('inst_a', $first['pair_bindings'][0]['installation_id']);

        // Switch active tenant connection on the SAME projection instance (simulating scoped runtime).
        $currentConn = $connB;
        $second = $projection->load(self::ACCOUNT_B, self::COMPANY_B);
        self::assertSame(2, $connectionCalls, 'Must call ScopedDatabasePort::connection() on every load().');
        self::assertSame(2, $connAHits, 'Tenant A connection must not be reused for Tenant B.');
        self::assertSame(2, $connBHits, 'Tenant B queries must execute on Tenant B active connection.');
        self::assertSame('inst_b', $second['pair_bindings'][0]['installation_id']);
    }

    #[Test]
    public function runtimeContextResolverEnforcesS04FailClosedScopeZeroOwnerBypassAndReadsSecurityDefinerMeta(): void
    {
        $dbActive = false;
        $tariffSawActiveDb = null;
        $seenSql = [];
        $activeScope = $this->makeScope(self::ACCOUNT_ID, self::COMPANY_A, self::USER_ID, self::ROLE_ID, 'company_owner');

        $poolRow = (object) [
            'slot_key' => 'app:accounting',
            'pool_state' => 'active',
            'purchased_seats' => 2,
            'assigned_seats' => 1,
            'grace_excess_seats' => 0,
            'grace_ends_at' => null,
            'pool_epoch' => 4,
        ];
        $assignmentRow = null; // Owner has NO personal seat assignment!
        $snapshotJson = json_encode([
            'pair_bindings' => [[
                'company_id' => self::COMPANY_A,
                'installation_id' => self::INSTALL_ID,
                'org_id' => self::ORG_A,
                'environment' => 'on_prem',
                'mapping_version' => 'm3',
                'mapping_confirmed' => true,
                'assignment_epoch' => 8,
                'owner_decision_confirmed' => true,
                'owner_contact' => self::OWNER_CONTACT,
                'owner_decided_at' => '2026-12-27T09:00:00Z',
            ]],
        ], JSON_THROW_ON_ERROR);

        $db = $this->createMock(Connection::class);
        $db->method('selectOne')->willReturnCallback(static function (string $sql) use (&$seenSql, &$poolRow, &$assignmentRow, $snapshotJson): mixed {
            $seenSql[] = $sql;
            if (str_contains($sql, 'FROM access.acc_seat_pool_caps')) {
                return $poolRow;
            }
            if (str_contains($sql, 'FROM access.acc_app_seat_assignments')) {
                return $assignmentRow;
            }
            if (str_contains($sql, 'integration.aifina_sibling_connection_status_v1')) {
                return (object) ['snapshot' => $snapshotJson];
            }
            self::fail('Unexpected direct SQL query: '.$sql);
        });

        $port = new class($db, $dbActive, $activeScope) implements ScopedDatabasePort {
            public function __construct(
                public Connection $db,
                public bool &$active,
                public ScopeContext &$scope,
            ) {}

            public function run(callable $fn): mixed
            {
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
                return $this->scope;
            }

            public function connection(): Connection
            {
                return $this->db;
            }
        };

        $tariff = new class($dbActive, $tariffSawActiveDb) implements TariffGatePort {
            public function __construct(
                private bool &$dbActive,
                private ?bool &$sawActive,
            ) {}

            public function withinRequest(\Closure $work): mixed
            {
                $this->sawActive = $this->dbActive;

                return $work($this);
            }

            public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
            {
                return in_array($featureKey, [AiFinaFederatedModule::TARIFF_SLOT, AiFinaFederatedModule::MIN_TARIFF_FEATURE], true);
            }

            public function requireFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): EntitlementDecision
            {
                throw new RuntimeException('Unused.');
            }

            public function limitFor(string $accountId, string $quotaKey, bool $write = false, int $minimumEpoch = 1, bool $localEntityCap = false): ?string
            {
                return null;
            }
        };

        $resolver = RuntimeSiblingConnectionStatusContextResolver::fromConfig($port, $tariff, [
            'environment' => 'cloud',
            'owner_contact' => 'fallback@example.invalid',
        ]);

        // Case 1: company_owner WITHOUT personal seat assignment gets zero owner bypass!
        $resolvedOwnerNoSeat = $resolver->resolve($this->makeProof());
        self::assertNotNull($resolvedOwnerNoSeat);
        self::assertFalse($tariffSawActiveDb, 'S04: TariffGatePort must run outside DB transaction.');
        self::assertTrue($resolvedOwnerNoSeat['context']->isAccountOwner);
        self::assertSame([], $resolvedOwnerNoSeat['context']->assignedAppSlots);
        self::assertSame(['app:accounting'], $resolvedOwnerNoSeat['context']->entitledTariffSlots);
        self::assertSame(['accounting.aifina_federation.enabled'], $resolvedOwnerNoSeat['context']->entitledFeatures);
        self::assertSame('no_seat_assigned', $resolvedOwnerNoSeat['seat_pool_metadata']['status']);
        self::assertFalse($resolvedOwnerNoSeat['seat_pool_metadata']['assignedSeatPresent']);
        self::assertSame('on_prem', $resolvedOwnerNoSeat['environment']);
        self::assertSame(self::OWNER_CONTACT, $resolvedOwnerNoSeat['owner_contact']);
        self::assertSame('confirmed', $resolvedOwnerNoSeat['owner_decision']['status']);
        foreach ($seenSql as $sql) {
            self::assertStringNotContainsString('FROM integration.sibling_connection_bindings', $sql);
        }

        // Case 2: active seat assignment grants personal slot & pool epoch.
        $assignmentRow = (object) [
            'status' => 'active',
            'pool_epoch' => 4,
            'cp_allocation_id' => '01960000-0000-7000-8000-000000000888',
        ];
        $resolvedWithSeat = $resolver->resolve($this->makeProof());
        self::assertNotNull($resolvedWithSeat);
        self::assertSame(['app:accounting'], $resolvedWithSeat['context']->assignedAppSlots);
        self::assertSame(4, $resolvedWithSeat['context']->appSeatEpoch);
        self::assertSame('active', $resolvedWithSeat['seat_snapshot']['status']);
        self::assertSame('ready', $resolvedWithSeat['seat_pool_metadata']['status']);
        self::assertTrue($resolvedWithSeat['seat_pool_metadata']['assignedSeatPresent']);

        // Case 3: scope mismatch fails closed (null).
        $activeScope = $this->makeScope(self::ACCOUNT_ID, self::COMPANY_B, self::USER_ID, self::ROLE_ID, 'company_owner');
        self::assertNull($resolver->resolve($this->makeProof()));

        // Case 4: absent TariffGatePort fails closed (empty entitlements, never fabricated).
        $activeScope = $this->makeScope(self::ACCOUNT_ID, self::COMPANY_A, self::USER_ID, self::ROLE_ID, 'company_owner');
        $noTariffResolver = RuntimeSiblingConnectionStatusContextResolver::fromConfig($port, null, []);
        $noTariff = $noTariffResolver->resolve($this->makeProof());
        self::assertNotNull($noTariff);
        self::assertSame([], $noTariff['context']->entitledTariffSlots);
        self::assertSame([], $noTariff['context']->entitledFeatures);
    }

    #[Test]
    public function proxymaCurlTransportFailsClosedOnInvalidOrUnconfiguredTarget(): void
    {
        $unconfigured = ProxymaCurlTransport::fromConfig(['base_url' => '']);
        self::assertSame(
            ['status' => 503, 'body' => ['error_code' => 'proxyma.unconfigured']],
            $unconfigured(['method' => 'GET', 'path' => '/federated/v1/connection/status']),
        );

        $insecureRemote = ProxymaCurlTransport::fromConfig(['base_url' => 'http://aifina.example.invalid']);
        self::assertSame(
            ['status' => 503, 'body' => ['error_code' => 'proxyma.invalid_base_url']],
            $insecureRemote(['method' => 'GET', 'path' => '/federated/v1/connection/status']),
        );

        $badPath = ProxymaCurlTransport::fromConfig(['base_url' => 'https://aifina.example.invalid']);
        self::assertSame(
            ['status' => 503, 'body' => ['error_code' => 'proxyma.invalid_path']],
            $badPath(['method' => 'GET', 'path' => "relative\r\npath"]),
        );
    }

    private function makeSnapshotConnection(string $accountId, string $companyId, string $installId, int &$hits): Connection
    {
        $snapshotJson = json_encode([
            'view' => 'sibling.connection.status',
            'account_id' => $accountId,
            'company_id' => $companyId,
            'pair_bindings' => [['company_id' => $companyId, 'installation_id' => $installId]],
            'sync_intents' => [],
            'local_reconciliation_position' => null,
            'has_unknown_o4' => false,
            'unfinished_intent_count' => 0,
            'q4_verified' => true,
            'warnings' => [],
        ], JSON_THROW_ON_ERROR);

        $conn = $this->createMock(Connection::class);
        $conn->method('selectOne')->willReturnCallback(static function (string $sql) use (&$hits, $snapshotJson): mixed {
            ++$hits;
            if (str_contains($sql, 'FROM mod.installed_apps')) {
                return null;
            }
            if (str_contains($sql, 'integration.aifina_sibling_connection_status_v1')) {
                return (object) ['snapshot' => $snapshotJson];
            }

            return null;
        });

        return $conn;
    }

    private function makeMutableScopedPort(Connection $db, bool $active = false): ScopedDatabasePort
    {
        $scope = $this->makeScope(self::ACCOUNT_ID, self::COMPANY_A, self::USER_ID, self::ROLE_ID, 'company_owner');

        return new readonly class($db, $active, $scope) implements ScopedDatabasePort {
            public function __construct(
                private Connection $db,
                private bool $active,
                private ScopeContext $scope,
            ) {}

            public function run(callable $fn): mixed
            {
                return $fn();
            }

            public function isActive(): bool
            {
                return $this->active;
            }

            public function scope(): ScopeContext
            {
                return $this->scope;
            }

            public function connection(): Connection
            {
                return $this->db;
            }
        };
    }

    private function makeScope(string $accountId, string $companyId, string $actorId, string $roleId, string $roleSlug): ScopeContext
    {
        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: $accountId,
            incarnation: 'inc_1',
            scopeId: $companyId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$companyId],
            actorId: $actorId,
            activeRoleId: $roleId,
            searchPath: SchemaSearchPath::from(['integration', 'access', 'mod', 'pg_temp']),
            activeRoleSlug: $roleSlug,
            scopeGucNoun: 'company',
            verifyBinding: false,
        );
    }

    private function makeProof(): AccessProof
    {
        return new class implements AccessProof {
            public function allows(string $capability): bool
            {
                return in_array($capability, $this->effectivePermissions(), true);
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
}
