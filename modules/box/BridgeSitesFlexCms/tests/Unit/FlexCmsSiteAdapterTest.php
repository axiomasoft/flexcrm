<?php

declare(strict_types=1);

namespace FlexCrm\Box\BridgeSitesFlexCms\Tests\Unit;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Kernel\Scope\SchemaSearchPath;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Kernel\Scope\ScopeMode;
use Flex\Operations\Bus\BusInTransactionGuard;
use Flex\Operations\Exceptions\BusInTransactionException;
use FlexCrm\Box\BridgeSitesFlexCms\FlexCmsSiteAdapter;
use FlexCrm\Box\ControlPlane\BoxLocalOperationExecutor;
use FlexCrm\Box\ControlPlane\BoxOperationRoleResolver;
use FlexCrm\Modules\Sites\Application\Ports\PublicSitePublisherPort;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class FlexCmsSiteAdapterTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';

    public function testImplementsPortAndRoutesPublishActivateLocally(): void
    {
        $dispatched = [];
        $adapter = new FlexCmsSiteAdapter(
            localDispatcher: static function (string $opId, array $payload, mixed $exec, ?string $key) use (&$dispatched): array {
                $dispatched[] = ['op' => $opId, 'payload' => $payload, 'key' => $key];

                return ['ok' => true];
            },
        );

        self::assertInstanceOf(PublicSitePublisherPort::class, $adapter);

        $pub = $adapter->publishRelease(self::ACCOUNT_ID, 'site-1', 'rel-2', str_repeat('c', 64), ['pages' => []]);
        self::assertSame('flexcms-box', $pub['target']);
        self::assertTrue($pub['published']);
        self::assertSame('cms.publication.publish_release', $dispatched[0]['op']);

        $act = $adapter->activateRelease(self::ACCOUNT_ID, 'site-1', 'rel-2', 'rel-1');
        self::assertSame('flexcms-box', $act['target']);
        self::assertSame('rel-1', $act['previousReleaseId']);
        self::assertTrue($act['activated']);
        self::assertSame('cms.publication.activate_release', $dispatched[1]['op']);
    }

    public function testSubmitLeadFromSiteFormRunsLocallyWithSetLocalRoleInTx1(): void
    {
        $log = [];
        $pdo = new BridgeFakePdo($log);
        $conn = new BridgeFakeConnection($pdo, $log);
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
            leadPayload: ['email' => 'buyer@example.com', 'source' => 'landing'],
            connection: $conn,
            scopeContext: $scope,
        );

        self::assertSame('local', $result['transport']);
        self::assertSame(0, $result['http_calls']);
        self::assertSame('crm.leads.create', $result['operation']);
        self::assertSame('crm_core_runtime', $result['role']);
        self::assertTrue($result['data']['created']);

        $trace = $executor->lastTrace();
        self::assertNotNull($trace);
        self::assertSame('SET LOCAL ROLE crm_core_runtime', $trace['tx1_statements'][0]);
        self::assertSame('BEGIN', $log[0]);
        self::assertSame('SET LOCAL ROLE crm_core_runtime', $log[1]);
    }

    public function testSubmitLeadRejectsOpenTransactionWithBusInTransaction(): void
    {
        $log = [];
        $pdo = new BridgeFakePdo($log);
        $pdo->beginTransaction();
        $conn = new BridgeFakeConnection($pdo, $log, txLevel: 1);

        $guard = new BusInTransactionGuard(static fn (): array => [$conn], topology: RuntimeTopology::ModularBox);
        $executor = new BoxLocalOperationExecutor(new BoxOperationRoleResolver(cmsEnabled: true), $guard);
        $adapter = new FlexCmsSiteAdapter(executor: $executor);

        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT_ID,
            incarnation: '1',
            scopeId: self::ACCOUNT_ID,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [self::ACCOUNT_ID],
            actorId: null,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['crm']),
        );

        $this->expectException(BusInTransactionException::class);
        $adapter->submitLeadFromSiteForm(['email' => 'buyer@example.com'], $conn, $scope);
    }
}

final class BridgeFakePdo extends PDO
{
    private bool $txOpen = false;

    /** @var list<string> */
    private array $log;

    /** @param list<string> $log */
    public function __construct(array &$log)
    {
        $this->log = &$log;
    }

    public function beginTransaction(): bool
    {
        $this->txOpen = true;
        $this->log[] = 'BEGIN';

        return true;
    }

    public function commit(): bool
    {
        $this->txOpen = false;
        $this->log[] = 'COMMIT';

        return true;
    }

    public function rollBack(): bool
    {
        $this->txOpen = false;
        $this->log[] = 'ROLLBACK';

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->txOpen;
    }

    public function exec(string $statement): int|false
    {
        $this->log[] = $statement;

        return 0;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $log = &$this->log;

        return new class($log) extends PDOStatement {
            /** @var list<string> */
            private array $log;

            /** @param list<string> $log */
            public function __construct(array &$log)
            {
                $this->log = &$log;
            }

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
            public function fetchColumn(int $column = 0): mixed
            {
                return 7001;
            }
        };
    }
}

final class BridgeFakeConnection implements ConnectionInterface
{
    /** @var list<string> */
    private array $log;

    /** @param list<string> $log */
    public function __construct(
        private readonly BridgeFakePdo $pdo,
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
