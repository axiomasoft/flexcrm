<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Box;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Kernel\Scope\SchemaSearchPath;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Kernel\Scope\ScopeMode;
use Flex\Operations\Bus\BusInTransactionGuard;
use Flex\Operations\Exceptions\BusInTransactionException;
use FlexCrm\Box\BridgeSitesFlexCms\FlexCmsSiteAdapter;
use FlexCrm\Box\ControlPlane\BoxControlPlane;
use FlexCrm\Box\ControlPlane\BoxLicenseConfig;
use FlexCrm\Box\ControlPlane\BoxLocalOperationExecutor;
use FlexCrm\Box\ControlPlane\BoxOperationRoleResolver;
use FlexCrm\Box\ControlPlane\TenantBindingVerifier;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class FlexCrmBoxSmokeTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';

    public function testProfilesSubsetCellsEditionsAndComposeInvariants(): void
    {
        $root = dirname(__DIR__, 2);
        $cells = json_decode((string) file_get_contents($root.'/architecture/manifests/cells.json'), true, 512, JSON_THROW_ON_ERROR);
        $profiles = json_decode((string) file_get_contents($root.'/architecture/manifests/profiles.json'), true, 512, JSON_THROW_ON_ERROR);
        $exceptions = json_decode((string) file_get_contents($root.'/architecture/manifests/version-exceptions.json'), true, 512, JSON_THROW_ON_ERROR);

        $cellsById = array_column($cells['cells'], null, 'id');
        self::assertArrayNotHasKey('box', $cellsById, 'box must never be a 7th cell in cells.json');

        $box = $profiles['profiles']['modular-box'];
        self::assertSame('modular-box', $box['topology']);
        self::assertNotContains('central', $box['cells']);
        self::assertTrue($box['database']['tenant_postgres_forbidden']);
        self::assertFalse($box['database']['createdb_required']);
        self::assertSame(19, $box['database']['major_version']);
        self::assertSame('enable_and_force', $box['database']['rls_mode']);
        self::assertSame(1, $box['runtime']['pm_max_requests']);
        self::assertTrue($box['runtime']['octane_forbidden']);

        foreach ($box['cells'] as $cellId) {
            self::assertSame('tenant', $cellsById[$cellId]['plane']);
            self::assertSame($cellsById[$cellId]['owned_schemas'], $box['database']['schemas_by_cell'][$cellId]);
            self::assertNotContains('ext', $box['database']['schemas_by_cell'][$cellId]);
            self::assertSame($cellsById[$cellId]['db_role_prefix'], $box['database']['roles_by_cell'][$cellId]['prefix']);
        }
        self::assertContains('meta', $box['database']['schemas_by_cell']['crm']);
        self::assertContains('realtime', $box['runtime']['processes']);
        self::assertContains('scheduler', $box['runtime']['processes']);

        $s21Ids = array_column($exceptions['s21_box_exceptions'], 'id');
        self::assertContains('box-cms-public-migrations', $s21Ids);

        foreach (['box-crm', 'box-crm-cms', 'box-crm-cms-store'] as $edition) {
            $editionPath = $root.'/editions/'.$edition.'/edition.json';
            self::assertFileExists($editionPath);
            $ed = json_decode((string) file_get_contents($editionPath), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('modular-box', $ed['topology']);
        }

        $compose = (string) file_get_contents($root.'/docker/box/compose.yaml');
        self::assertStringContainsString('pgvector/pgvector:pg19', $compose);
        self::assertStringContainsString('docker/app.Dockerfile', $compose);
        self::assertStringContainsString('fpm-pool.conf.tmpl', $compose);
        self::assertStringContainsString('FPM_EFFECTIVE_MAX_REQUESTS: "1"', $compose);
        self::assertStringContainsString('OCTANE_FORBIDDEN: "true"', $compose);
        self::assertStringContainsString('box-realtime:', $compose);
        self::assertStringContainsString('box-scheduler:', $compose);
        self::assertStringNotContainsString('modules/central', $compose);
        self::assertStringNotContainsString('octane:start', $compose);

        $boxLock = json_decode((string) file_get_contents($root.'/apps/box/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        $lockedNames = array_column(array_merge($boxLock['packages'] ?? [], $boxLock['packages-dev'] ?? []), 'name');
        self::assertNotContains('axiomasoft/tenant-postgres', $lockedNames);
    }

    public function testLeadCreateFromSiteFormUsesLocalTransportWithSetLocalRoleAndNoHttp(): void
    {
        $log = [];
        $pdo = new SmokeFakePdo($log);
        $conn = new SmokeFakeConnection($pdo, $log);

        $executor = new BoxLocalOperationExecutor(new BoxOperationRoleResolver(cmsEnabled: true));
        $adapter = new FlexCmsSiteAdapter(executor: $executor);

        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT_ID,
            incarnation: '1',
            scopeId: self::ACCOUNT_ID,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [self::ACCOUNT_ID],
            actorId: '01940000-0000-7000-8000-000000000010',
            activeRoleId: '01940000-0000-7000-8000-000000000020',
            searchPath: SchemaSearchPath::from(['crm', 'sites']),
        );

        $result = $adapter->submitLeadFromSiteForm(
            leadPayload: ['email' => 'lead@example.test', 'site_id' => 'site-1'],
            connection: $conn,
            scopeContext: $scope,
        );

        self::assertSame('local', $result['transport']);
        self::assertSame(0, $result['http_calls']);
        self::assertSame('crm.leads.create', $result['operation']);
        self::assertSame('crm_core_runtime', $result['role']);
        self::assertSame('BEGIN', $log[0]);
        self::assertSame('SET LOCAL ROLE crm_core_runtime', $log[1]);
        self::assertSame('COMMIT', $log[array_key_last($log)]);

        // BusInTransactionGuard rejects dispatch inside an already open transaction.
        $pdo->beginTransaction();
        $openConn = new SmokeFakeConnection($pdo, $log, txLevel: 1);
        $guardedExecutor = new BoxLocalOperationExecutor(
            new BoxOperationRoleResolver(cmsEnabled: true),
            new BusInTransactionGuard(static fn (): array => [$openConn], topology: RuntimeTopology::ModularBox),
        );
        $guardedAdapter = new FlexCmsSiteAdapter(executor: $guardedExecutor);

        $this->expectException(BusInTransactionException::class);
        $guardedAdapter->submitLeadFromSiteForm(['email' => 'blocked@example.test'], $openConn, $scope);
    }

    public function testBoxControlPlaneServesEntitlementsQuotasAndAiMeteringLocally(): void
    {
        $keys = TenantBindingVerifier::generateKeyPair();
        $cp = new BoxControlPlane(new BoxLicenseConfig(
            accountId: self::ACCOUNT_ID,
            planCode: 'box-crm-cms',
            enabledModules: ['crm', 'sites', 'ai'],
            maxSeats: 3,
            maxStorageBytes: 5368709120,
            aiTokenBudgetMonthly: 5000,
            expiresAtIso: '2029-01-01T00:00:00Z',
        ));

        $snap = $cp->entitlementsSnapshot($keys['secret_key'], $keys['key_id']);
        self::assertSame('box_control_plane', $snap['mode']);
        self::assertNotEmpty($snap['signature']);
        self::assertSame(1, $cp->acquireSeat('user-1')['seats_used']);
        self::assertSame(250, $cp->recordAiUsage('ai.draft', 150, 100)['total_tokens']);
    }
}

final class SmokeFakePdo extends PDO
{
    private bool $txOpen = false;
    /** @var list<string> */
    private array $log;

    /** @param list<string> $log */
    public function __construct(array &$log)
    {
        $this->log = &$log;
    }

    public function beginTransaction(): bool { $this->txOpen = true; $this->log[] = 'BEGIN'; return true; }
    public function commit(): bool { $this->txOpen = false; $this->log[] = 'COMMIT'; return true; }
    public function rollBack(): bool { $this->txOpen = false; $this->log[] = 'ROLLBACK'; return true; }
    public function inTransaction(): bool { return $this->txOpen; }
    public function exec(string $statement): int|false { $this->log[] = $statement; return 0; }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $log = &$this->log;
        return new class($log) extends PDOStatement {
            /** @var list<string> */
            private array $log;
            /** @param list<string> $log */
            public function __construct(array &$log) { $this->log = &$log; }
            public function execute(?array $params = null): bool
            {
                if (is_array($params) && isset($params[0])) {
                    $this->log[] = 'set_config:'.$params[0];
                }
                return true;
            }
        };
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return new class extends PDOStatement {
            public function fetchColumn(int $column = 0): mixed { return 9001; }
        };
    }
}

final class SmokeFakeConnection implements ConnectionInterface
{
    /** @var list<string> */
    private array $log;

    /** @param list<string> $log */
    public function __construct(
        private readonly SmokeFakePdo $pdo,
        array &$log,
        private int $txLevel = 0,
    ) {
        $this->log = &$log;
    }

    public function getRawPdo(): PDO { return $this->pdo; }
    public function getPdo(): PDO { return $this->pdo; }
    public function beginTransaction(): void { $this->txLevel++; $this->pdo->beginTransaction(); }
    public function commit(): void { $this->txLevel = max(0, $this->txLevel - 1); $this->pdo->commit(); }
    public function rollBack($toLevel = null): void { $this->txLevel = is_int($toLevel) ? $toLevel : max(0, $this->txLevel - 1); $this->pdo->rollBack(); }
    public function transactionLevel(): int { return $this->txLevel; }
    public function statement($query, $bindings = []): bool { $this->log[] = (string) $query; return true; }
    public function affectingStatement($query, $bindings = []): int { return 0; }
    public function unprepared($query): bool { $this->log[] = (string) $query; return true; }
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array { return []; }
    public function selectResultSets($query, $bindings = [], $useReadPdo = true): array { return []; }
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): \Generator { yield from []; }
    public function insert($query, $bindings = []): bool { return true; }
    public function update($query, $bindings = []): int { return 0; }
    public function delete($query, $bindings = []): int { return 0; }
    public function table($table, $as = null): mixed { return null; }
    public function raw($value): mixed { return $value; }
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function transaction(\Closure $callback, $attempts = 1): mixed { return $callback($this); }
    public function pretend(\Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'flexcrm_box'; }
    public function getName(): string { return 'box'; }
    public function getReadPdo(): PDO { return $this->pdo; }
    public function getSchemaGrammar(): mixed { return null; }
    public function getQueryGrammar(): mixed { return null; }
    public function getPostProcessor(): mixed { return null; }
    public function getTablePrefix(): string { return ''; }
    public function getDriverName(): string { return 'pgsql'; }
}
