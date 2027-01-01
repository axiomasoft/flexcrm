<?php

declare(strict_types=1);

namespace FlexCrm\Box\ControlPlane\Tests\Unit;

use Flex\Kernel\Database\IsolationLevel;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Kernel\Scope\SchemaSearchPath;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Kernel\Scope\ScopeMode;
use Flex\Operations\Bus\BusInTransactionGuard;
use Flex\Operations\Exceptions\BusInTransactionException;
use FlexCrm\Box\ControlPlane\BoxControlPlane;
use FlexCrm\Box\ControlPlane\BoxControlPlaneServiceProvider;
use FlexCrm\Box\ControlPlane\BoxLicenseConfig;
use FlexCrm\Box\ControlPlane\BoxLocalOperationExecutor;
use FlexCrm\Box\ControlPlane\BoxOperationRoleResolver;
use FlexCrm\Box\ControlPlane\TenantBindingRecord;
use FlexCrm\Box\ControlPlane\TenantBindingVerifier;
use Illuminate\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BoxControlPlaneTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';

    public function testTenantBindingEd25519SignVerifyAndTamperRejection(): void
    {
        $verifier = new TenantBindingVerifier();
        $keys = TenantBindingVerifier::generateKeyPair();

        $unsigned = new TenantBindingRecord(
            bindingId: 1,
            planeKind: 'tenant_data',
            accountId: self::ACCOUNT_ID,
            incarnation: 1,
            recoveryGeneration: 0,
            resourceRef: 'account:'.self::ACCOUNT_ID,
            templateVersion: 1,
            schemaDigest: str_repeat('a', 64),
            schemaDigestSignature: null,
            signingKid: $keys['key_id'],
            legalHoldActive: false,
        );

        $signature = $verifier->signRecord($unsigned, $keys['secret_key']);
        $signed = new TenantBindingRecord(
            bindingId: $unsigned->bindingId,
            planeKind: $unsigned->planeKind,
            accountId: $unsigned->accountId,
            incarnation: $unsigned->incarnation,
            recoveryGeneration: $unsigned->recoveryGeneration,
            resourceRef: $unsigned->resourceRef,
            templateVersion: $unsigned->templateVersion,
            schemaDigest: $unsigned->schemaDigest,
            schemaDigestSignature: $signature,
            signingKid: $unsigned->signingKid,
            legalHoldActive: $unsigned->legalHoldActive,
        );

        $verifier->verifyRecord($signed, $keys['public_key']);
        self::assertTrue(str_starts_with($keys['key_id'], 'box-ed25519:'));

        $tampered = new TenantBindingRecord(
            bindingId: $signed->bindingId,
            planeKind: $signed->planeKind,
            accountId: $signed->accountId,
            incarnation: $signed->incarnation,
            recoveryGeneration: $signed->recoveryGeneration,
            resourceRef: $signed->resourceRef,
            templateVersion: $signed->templateVersion,
            schemaDigest: str_repeat('b', 64),
            schemaDigestSignature: $signed->schemaDigestSignature,
            signingKid: $signed->signingKid,
            legalHoldActive: $signed->legalHoldActive,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ed25519 signature verification failed');
        $verifier->verifyRecord($tampered, $keys['public_key']);
    }

    public function testBoxControlPlaneManagesEntitlementsQuotasAndAiMetering(): void
    {
        $keys = TenantBindingVerifier::generateKeyPair();
        $cp = new BoxControlPlane(new BoxLicenseConfig(
            accountId: self::ACCOUNT_ID,
            planCode: 'box-enterprise',
            enabledModules: ['crm', 'sites', 'ai'],
            maxSeats: 2,
            maxStorageBytes: 1024 * 1024,
            aiTokenBudgetMonthly: 1000,
            expiresAtIso: '2028-01-01T00:00:00Z',
        ));

        $snapshot = $cp->entitlementsSnapshot($keys['secret_key'], $keys['key_id']);
        self::assertSame('box_control_plane', $snapshot['mode']);
        self::assertSame(['ai', 'crm', 'sites'], $snapshot['enabled_modules']);
        self::assertNotNull($snapshot['signature']);
        self::assertSame($keys['key_id'], $snapshot['signing_kid']);
        self::assertTrue($cp->hasEntitlement('crm'));
        self::assertFalse($cp->hasEntitlement('billing'));

        self::assertSame(1, $cp->acquireSeat('u1')['seats_used']);
        self::assertSame(2, $cp->acquireSeat('u2')['seats_used']);
        self::assertSame(0, $cp->quotaStatus()['seats_available']);

        try {
            $cp->acquireSeat('u3');
            self::fail('Expected seat quota exception.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('seat quota exceeded', $e->getMessage());
        }

        self::assertTrue($cp->releaseSeat('u1')['released']);
        self::assertSame(1, $cp->quotaStatus()['seats_available']);

        $usage = $cp->recordAiUsage('ai.analyze', 400, 200);
        self::assertSame(600, $usage['total_tokens']);
        self::assertSame(400, $cp->aiMeteringSummary()['budget_remaining']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AI token budget exceeded');
        $cp->recordAiUsage('ai.overflow', 300, 200);
    }

    public function testRoleResolverMapsAllTenantPrefixesAndGatesCms(): void
    {
        $crmOnly = new BoxOperationRoleResolver(cmsEnabled: false);
        self::assertSame('crm_core_runtime', $crmOnly->resolveRole('crm.leads.create'));
        self::assertSame('office_files_runtime', $crmOnly->resolveRole('files.nodes.read'));
        self::assertSame('messenger_runtime', $crmOnly->resolveRole('messenger.channels.send'));
        self::assertSame('feed_runtime', $crmOnly->resolveRole('feed.posts.list'));
        self::assertSame('ai_gateway_runtime', $crmOnly->resolveRole('ai.knowkit.query'));

        $withCms = new BoxOperationRoleResolver(cmsEnabled: true);
        self::assertSame('cms_runtime', $withCms->resolveRole('cms.publication.publish_release'));
        self::assertSame('public,pg_temp', $withCms->resolveSearchPath('cms_runtime'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('CMS-enabled');
        $crmOnly->resolveRole('cms.publication.publish_release');
    }

    public function testLocalOperationExecutorSetsLocalRoleFirstInTx1AndSetsFreshGucs(): void
    {
        $log = [];
        $pdo = new FakeBoxPdo($log);
        $connection = new FakeBoxConnection($pdo, $log);

        $executor = new BoxLocalOperationExecutor(new BoxOperationRoleResolver(cmsEnabled: false));
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT_ID,
            incarnation: '1',
            scopeId: self::ACCOUNT_ID,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [self::ACCOUNT_ID],
            actorId: '01940000-0000-7000-8000-000000000010',
            activeRoleId: '01940000-0000-7000-8000-000000000020',
            searchPath: SchemaSearchPath::from(['crm', 'org']),
        );

        $result = $executor->execute(
            connection: $connection,
            operationId: 'crm.leads.create',
            scopeContext: $scope,
            handler: static function () use (&$log): array {
                $log[] = 'handler';

                return ['lead_id' => '01940000-0000-7000-8000-000000000099'];
            },
            isolation: IsolationLevel::ReadCommitted,
        );

        self::assertSame('01940000-0000-7000-8000-000000000099', $result['lead_id']);
        $trace = $executor->lastTrace();
        self::assertNotNull($trace);
        self::assertSame('local', $trace['transport']);
        self::assertSame(0, $trace['http_calls']);
        self::assertSame('crm_core_runtime', $trace['role']);
        self::assertSame('SET LOCAL ROLE crm_core_runtime', $trace['tx1_statements'][0]);
        self::assertContains('set_config:flexcrm.account_id', $trace['tx1_statements']);
        self::assertContains('set_config:search_path', $trace['tx1_statements']);

        self::assertSame('BEGIN', $log[0]);
        $setRoleIndex = array_search('SET LOCAL ROLE crm_core_runtime', $log, true);
        $handlerIndex = array_search('handler', $log, true);
        self::assertIsInt($setRoleIndex);
        self::assertIsInt($handlerIndex);
        self::assertLessThan($handlerIndex, $setRoleIndex);
        self::assertSame('COMMIT', $log[array_key_last($log)]);
    }

    public function testLocalOperationExecutorRejectsDispatchInsideOpenTransaction(): void
    {
        $log = [];
        $pdo = new FakeBoxPdo($log);
        $pdo->beginTransaction();
        $connection = new FakeBoxConnection($pdo, $log, txLevel: 1);

        $guard = new BusInTransactionGuard(static fn (): array => [$connection], topology: RuntimeTopology::ModularBox);
        $executor = new BoxLocalOperationExecutor(new BoxOperationRoleResolver(), $guard);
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

        try {
            $executor->execute($connection, 'crm.leads.create', $scope, static fn (): array => []);
            self::fail('Expected BusInTransactionException.');
        } catch (BusInTransactionException $e) {
            self::assertSame(409, $e->status);
            self::assertStringContainsString('bus_in_transaction', $e->errorCode);
        }
    }

    public function testLocalOperationExecutorRejectsDispatchInsideOpenTransactionWithDefaultConstructor(): void
    {
        $log = [];
        $pdo = new FakeBoxPdo($log);
        $pdo->beginTransaction();
        $connection = new FakeBoxConnection($pdo, $log, txLevel: 1);

        $executor = new BoxLocalOperationExecutor(new BoxOperationRoleResolver());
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

        try {
            $executor->execute($connection, 'crm.leads.create', $scope, static fn (): array => []);
            self::fail('Expected BusInTransactionException.');
        } catch (BusInTransactionException $e) {
            self::assertSame(409, $e->status);
            self::assertStringContainsString('bus_in_transaction', $e->errorCode);
            self::assertSame(RuntimeTopology::ModularBox, $e->topology);
            self::assertSame('crm.leads.create', $e->operationId);
            self::assertSame('local', $e->route);
        }
    }

    public function testControlPlaneServiceProviderWiresBoundBusInTransactionGuard(): void
    {
        $app = new Application(dirname(__DIR__, 4));
        $app->instance('config', new Repository(['box' => ['cms_enabled' => false]]));

        $log = [];
        $openPdo = new FakeBoxPdo($log);
        $openPdo->beginTransaction();
        $openConn = new FakeBoxConnection($openPdo, $log, txLevel: 1);
        $app->instance(
            BusInTransactionGuard::class,
            new BusInTransactionGuard(static fn (): array => [$openConn], topology: RuntimeTopology::ModularBox),
        );

        (new BoxControlPlaneServiceProvider($app))->register();
        $executor = $app->make(BoxLocalOperationExecutor::class);

        $cleanLog = [];
        $cleanPdo = new FakeBoxPdo($cleanLog);
        $cleanConn = new FakeBoxConnection($cleanPdo, $cleanLog, txLevel: 0);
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

        try {
            $executor->execute($cleanConn, 'crm.leads.create', $scope, static fn (): array => []);
            self::fail('Expected BusInTransactionException.');
        } catch (BusInTransactionException $e) {
            self::assertSame(409, $e->status);
            self::assertStringContainsString('bus_in_transaction', $e->errorCode);
        }
    }
}

final class FakeBoxPdo extends PDO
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

        return new class($log, $query) extends PDOStatement {
            /** @var list<string> */
            private array $log;

            private string $query;

            /** @param list<string> $log */
            public function __construct(array &$log, string $query)
            {
                $this->log = &$log;
                $this->query = $query;
            }

            public function execute(?array $params = null): bool
            {
                if (is_array($params) && isset($params[0])) {
                    $this->log[] = 'set_config:'.$params[0].'='.$params[1];
                } else {
                    $this->log[] = $this->query;
                }

                return true;
            }
        };
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->log[] = $query;

        return new class extends PDOStatement {
            public function fetchColumn(int $column = 0): mixed
            {
                return 4242;
            }
        };
    }
}

final class FakeBoxConnection implements ConnectionInterface
{
    /** @var list<string> */
    private array $log;

    /** @param list<string> $log */
    public function __construct(
        private readonly FakeBoxPdo $pdo,
        array &$log,
        private int $txLevel = 0,
    ) {
        $this->log = &$log;
    }

    public function getRawPdo(): PDO
    {
        return $this->pdo;
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function beginTransaction(): void
    {
        $this->txLevel++;
        $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->txLevel = max(0, $this->txLevel - 1);
        $this->pdo->commit();
    }

    public function rollBack($toLevel = null): void
    {
        $this->txLevel = is_int($toLevel) ? $toLevel : max(0, $this->txLevel - 1);
        $this->pdo->rollBack();
    }

    public function transactionLevel(): int
    {
        return $this->txLevel;
    }

    public function statement($query, $bindings = []): bool
    {
        $this->log[] = (string) $query;

        return true;
    }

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
