<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Operations\CrmOperationIntentRepository;
use Commerz\Pagination\Page;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Returns\Contracts\Returns;
use Commerz\Sales\Returns\Data\CancelReturn;
use Commerz\Sales\Returns\Data\ListReturns;
use Commerz\Sales\Returns\Data\ReceiveReturn;
use Commerz\Sales\Returns\Data\RequestReturn;
use Commerz\Sales\Returns\Data\ReturnId;
use Commerz\Sales\Returns\Data\ReturnView;
use Commerz\Sales\Returns\Enums\ReturnDisposition;
use Commerz\Sales\Returns\Enums\ReturnStatus;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Commerce\Application\Services\OrderReturnCoordinator;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ReconcileStockOrderRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

if (is_file(dirname(__DIR__, 3).'/vendor/autoload.php')) {
    require_once dirname(__DIR__, 3).'/vendor/autoload.php';
} elseif (is_file('/opt/flexcrm/apps/crm/vendor/autoload.php')) {
    require_once '/opt/flexcrm/apps/crm/vendor/autoload.php';
}
spl_autoload_register(static function (string $class): void {
    foreach ([
        'FlexCrm\\Modules\\Commerce\\' => dirname(__DIR__, 5).'/modules/crm/Commerce/src/',
        'App\\' => dirname(__DIR__, 3).'/app/',
    ] as $prefix => $baseDir) {
        if (str_starts_with($class, $prefix)) {
            $path = $baseDir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require_once $path;
            }
            return;
        }
    }
}, true, true);

#[Group('integration')]
final class OrderReturnCoordinatorTest extends TestCase
{
    private const string ACCOUNT_ID = '90000000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '10000000-0000-7000-8000-000000000001';
    private const string COMPANY_B = '10000000-0000-7000-8000-000000000002';
    private const string ACTOR_1 = '20000000-0000-7000-8000-000000000001';
    private const string ACTOR_2 = '20000000-0000-7000-8000-000000000002';
    private const string INCARNATION = '09000000-0000-7000-8000-000000000002';
    private const string GENERATION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $database = '';
    private ?PDO $adminPdo = null;
    private ?PDO $runtimePdo = null;
    private ?PostgresConnection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();

        $runId = getenv('FLEXCRM_TEST_RUN_ID') ?: bin2hex(random_bytes(4));
        $this->database = 'flexcrm_test_'.strtolower($runId).'_f73ret_'.bin2hex(random_bytes(3));

        $this->adminPdo = $this->connectPdo($this->env('TEST_PGMAINTENANCE_DB', 'postgres'));
        $this->adminPdo->exec('CREATE DATABASE '.$this->database.' TEMPLATE template_flexcrm_v1');

        $dbAdmin = $this->connectPdo($this->database);
        $dbAdmin->exec(
            "INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation) VALUES (true, 'tenant.binding/1', 'tenant-postgres', 'account:".self::ACCOUNT_ID."', '".self::INCARNATION."', '".self::GENERATION."') ON CONFLICT (singleton) DO UPDATE SET resource_ref = EXCLUDED.resource_ref, incarnation = EXCLUDED.incarnation, recovery_generation = EXCLUDED.recovery_generation;"
        );
        $dbAdmin->exec('SET ROLE crm_core_owner;');
        $dbAdmin->exec($this->extractMigrationSql());
        $dbAdmin = null;

        $this->runtimePdo = $this->connectPdo($this->database);
        $this->runtimePdo->exec('SET SESSION AUTHORIZATION crm_core_runtime');
        $this->setActorScope(self::COMPANY_A, self::ACTOR_1);
        $this->connection = new PostgresConnection($this->runtimePdo, $this->database);
    }

    protected function tearDown(): void
    {
        $this->connection = null;
        $this->runtimePdo = null;

        if ($this->adminPdo !== null && $this->database !== '') {
            $stmt = $this->adminPdo->prepare(
                'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()'
            );
            $stmt->execute([$this->database]);
            $this->adminPdo->exec('DROP DATABASE IF EXISTS '.$this->database);
        }
        $this->adminPdo = null;

        parent::tearDown();
    }

    public function testTwoOperatorsShareOperationIdViaNarrowProjectionAndGeneralReadReturnsZeroRows(): void
    {
        $fakeReturns = $this->bindFakeReturns();
        $orderId = UuidV7::generate();
        $lineId = UuidV7::generate();
        $requestRef = UuidV7::generate();
        $locationId = UuidV7::generate();

        // Operator 1 requests return
        $coord1 = $this->coordinator(self::COMPANY_A, self::ACTOR_1);
        $req1 = $coord1->request(
            orderId: $orderId,
            returnRequestRef: $requestRef,
            lines: [['orderLineId' => $lineId, 'quantity' => 1, 'reason' => 'damaged']],
            clientKey: 'client-k-operator-1',
        );
        self::assertFalse($req1['replayed']);
        self::assertNotNull($req1['returnId']);
        self::assertSame(1, $fakeReturns->requestCalls);

        // Mark request intent succeeded in DB (simulating worker settlement) so receive can link to it
        $this->markIntentSucceeded($req1['operationId'], $req1['returnId']);

        // Switch to Operator 2 with a different clientKey: gets SAME operationId & returnId without calling Returns::request again
        $this->setActorScope(self::COMPANY_A, self::ACTOR_2);
        $coord2 = $this->coordinator(self::COMPANY_A, self::ACTOR_2);
        $req2 = $coord2->request(
            orderId: $orderId,
            returnRequestRef: $requestRef,
            lines: [['orderLineId' => $lineId, 'quantity' => 1, 'reason' => 'damaged']],
            clientKey: 'client-k-operator-2',
        );
        self::assertTrue($req2['replayed']);
        self::assertSame($req1['operationId'], $req2['operationId']);
        self::assertSame($req1['returnId'], $req2['returnId']);
        self::assertSame(1, $fakeReturns->requestCalls);

        // General read_operation_intent_v1 for Operator 2 MUST return 0 rows!
        $generalRead = $this->connection->selectOne(
            'SELECT * FROM crm.read_operation_intent_v1(?,?,?,?,?,?)',
            [self::ACCOUNT_ID, self::COMPANY_A, 'commerce.order.inventory', $req1['operationId'], self::INCARNATION, self::GENERATION],
            false,
        );
        self::assertNull($generalRead);

        // Operator 2 receives return without restock (stays in inspection)
        $rec2 = $coord2->receive(
            orderId: $orderId,
            returnRequestRef: $requestRef,
            returnId: $req1['returnId'],
            lines: [['orderLineId' => $lineId, 'quantity' => 1, 'restock' => false, 'locationId' => $locationId]],
            clientKey: 'client-receive-2',
        );
        self::assertFalse($rec2['replayed']);
        self::assertSame('inspection', $rec2['placement']);
        self::assertSame(1, $fakeReturns->receiveCalls);

        $this->markIntentSucceeded($rec2['operationId'], $req1['returnId']);

        // Operator 1 replays receive with different clientKey -> gets SAME operationId, single receive call!
        $this->setActorScope(self::COMPANY_A, self::ACTOR_1);
        $rec1 = $coord1->receive(
            orderId: $orderId,
            returnRequestRef: $requestRef,
            returnId: $req1['returnId'],
            lines: [['orderLineId' => $lineId, 'quantity' => 1, 'restock' => false, 'locationId' => $locationId]],
            clientKey: 'client-receive-1',
        );
        self::assertTrue($rec1['replayed']);
        self::assertSame($rec2['operationId'], $rec1['operationId']);
        self::assertSame(1, $fakeReturns->receiveCalls);
    }

    public function testChangedPlacementConflictsAndNewRefAllowsSecondReturn(): void
    {
        $fakeReturns = $this->bindFakeReturns();
        $orderId = UuidV7::generate();
        $lineId = UuidV7::generate();
        $ref1 = UuidV7::generate();
        $locationId = UuidV7::generate();

        $coord1 = $this->coordinator(self::COMPANY_A, self::ACTOR_1);
        $req1 = $coord1->request($orderId, $ref1, [['orderLineId' => $lineId, 'quantity' => 1, 'reason' => 'wrong_size']]);
        $this->markIntentSucceeded($req1['operationId'], $req1['returnId']);

        $rec1 = $coord1->receive(
            $orderId,
            $ref1,
            $req1['returnId'],
            [['orderLineId' => $lineId, 'quantity' => 1, 'restock' => false, 'locationId' => $locationId]],
        );
        $this->markIntentSucceeded($rec1['operationId'], $req1['returnId']);

        // Conflict when placement changes from inspection (restock=false) to restock=true for same returnId
        try {
            $coord1->receive(
                $orderId,
                $ref1,
                $req1['returnId'],
                [['orderLineId' => $lineId, 'quantity' => 1, 'restock' => true, 'locationId' => $locationId]],
            );
            self::fail('Expected commerce.return_digest_mismatch conflict');
        } catch (DomainProblem $problem) {
            self::assertSame('commerce.return_digest_mismatch', $problem->errorCode);
        }

        // Another allowed return of the same quantities with a NEW returnRequestRef succeeds
        $ref2 = UuidV7::generate();
        $req2 = $coord1->request($orderId, $ref2, [['orderLineId' => $lineId, 'quantity' => 1, 'reason' => 'wrong_size']]);
        self::assertFalse($req2['replayed']);
        self::assertNotSame($req1['operationId'], $req2['operationId']);
        self::assertSame(2, $fakeReturns->requestCalls);
    }

    public function testForeignOrderRevokedPermissionWrongStageWrongRefAndSpoofedOperationIdReturnNothing(): void
    {
        $this->bindFakeReturns();
        $orderId = UuidV7::generate();
        $lineId = UuidV7::generate();
        $ref = UuidV7::generate();

        $coord = $this->coordinator(self::COMPANY_A, self::ACTOR_1);
        $req = $coord->request($orderId, $ref, [['orderLineId' => $lineId, 'quantity' => 1, 'reason' => 'defect']]);

        // Foreign order -> null
        self::assertNull($coord->readProjection(UuidV7::generate(), $ref, 'request', null, null, $req['operationId']));
        // Wrong ref -> null
        self::assertNull($coord->readProjection($orderId, UuidV7::generate(), 'request', null, null, $req['operationId']));
        // Spoofed operationId -> null
        self::assertNull($coord->readProjection($orderId, $ref, 'request', null, null, UuidV7::generate()));
        // Wrong stage (unconfirmed receive) -> null
        self::assertNull($coord->readProjection($orderId, $ref, 'receive', UuidV7::generate(), null, $req['operationId']));

        // Revoked permission -> denied
        $revokedCoord = $this->coordinator(self::COMPANY_A, self::ACTOR_1, static function (): void {
            throw CommerceProblems::denied();
        });
        $this->expectException(DomainProblem::class);
        $revokedCoord->readProjection($orderId, $ref, 'request', null, null, $req['operationId']);
    }

    private function coordinator(string $companyId, string $actorId, ?\Closure $authorizer = null): OrderReturnCoordinator
    {
        $port = $this->scopedPort($companyId, $actorId);
        $jcs = new JcsCanonicalizer();

        return new OrderReturnCoordinator(
            intents: new CrmOperationIntentRepository($port, $jcs, true),
            repository: new ReconcileStockOrderRepository($port),
            jcs: $jcs,
            authorizer: $authorizer,
        );
    }

    private function markIntentSucceeded(string $operationId, string $resultRef): void
    {
        $dbAdmin = $this->connectPdo($this->database);
        $stmt = $dbAdmin->prepare(
            "UPDATE crm.operation_intents SET state = 'succeeded', result_ref = ?, receipt_digest = input_digest WHERE operation_id = ?"
        );
        $stmt->execute([$resultRef, $operationId]);
    }

    private function scopedPort(string $companyId, string $actorId): ScopedDatabasePort
    {
        $conn = $this->connection;
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT_ID,
            incarnation: self::INCARNATION,
            scopeId: $companyId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$companyId],
            actorId: $actorId,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['crm', 'commerce', 'public']),
            binding: new TenantBindingExpectation(
                resourceRef: 'account:'.self::ACCOUNT_ID,
                incarnation: self::INCARNATION,
                recoveryGeneration: self::GENERATION,
            ),
        );

        return new readonly class($conn, $scope) implements ScopedDatabasePort
        {
            public function __construct(private Connection $conn, private ScopeContext $scope) {}

            public function run(callable $callback, ?SchemaSearchPath $searchPath = null): mixed
            {
                return $callback();
            }

            public function connection(): Connection
            {
                return $this->conn;
            }

            public function scope(): ScopeContext
            {
                return $this->scope;
            }

            public function isActive(): bool
            {
                return true;
            }
        };
    }

    private function bindFakeReturns(): FakeCommerzReturns
    {
        $fake = new FakeCommerzReturns();
        Container::getInstance()->instance(Returns::class, $fake);

        return $fake;
    }

    private function setActorScope(string $companyId, string $actorId): void
    {
        $this->runtimePdo->exec("SET flexcrm.account_id = '".self::ACCOUNT_ID."'");
        $this->runtimePdo->exec("SET flexcrm.company_id = '".$companyId."'");
        $this->runtimePdo->exec("SET flexcrm.visible_company_ids = '{".$companyId."}'");
        $this->runtimePdo->exec("SET flexcrm.company_mode = 'scoped'");
        $this->runtimePdo->exec("SET flexcrm.actor_id = '".$actorId."'");
    }

    private function extractMigrationSql(): string
    {
        $path = dirname(__DIR__, 3).'/database/migrations/2026_12_18_001073_read_commerce_order_return.php';
        $source = file_get_contents($path);
        if (! is_string($source) || ! preg_match("/<<<'SQL'\n(.*?)\nSQL\);/s", $source, $m)) {
            throw new RuntimeException('Cannot extract SQL from 2026_12_18_001073_read_commerce_order_return.php');
        }

        return $m[1];
    }

    private function connectPdo(string $database): PDO
    {
        $host = $this->env('TEST_PGHOST', 'flexcrm-crmfunc-pg19');
        $port = $this->env('TEST_PGPORT', '5432');
        $user = $this->env('TEST_PGUSER', 'postgres');
        $pass = $this->env('TEST_PGPASSWORD', 'postgres');

        return new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database),
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    private function env(string $key, string $default): string
    {
        $val = getenv($key);

        return ($val !== false && $val !== '') ? $val : $default;
    }
}

final class FakeCommerzReturns implements Returns
{
    public int $requestCalls = 0;
    public int $receiveCalls = 0;

    /** @var array<string, ReturnView> */
    private array $byKey = [];

    /** @var array<string, ReturnView> */
    private array $byId = [];

    public function request(RequestReturn $command): ReturnView
    {
        $this->requestCalls++;
        $k = $command->idempotencyKey?->value ?? UuidV7::generate();
        if (isset($this->byKey[$k])) {
            return $this->byKey[$k];
        }
        $id = ReturnId::fromString(UuidV7::generate());
        $view = new ReturnView(
            id: $id,
            order: $command->order,
            status: ReturnStatus::Requested,
            lines: [],
            reason: is_string($command->reason) ? $command->reason : null,
            locationCode: null,
            receivedAt: null,
            createdAt: new DateTimeImmutable(),
            disposition: null,
            returnReason: null,
        );
        $this->byKey[$k] = $view;
        $this->byId[$id->value] = $view;

        return $view;
    }

    public function receive(ReceiveReturn $command): ReturnView
    {
        $this->receiveCalls++;
        $existing = $this->byId[$command->return->value] ?? null;
        $view = new ReturnView(
            id: $command->return,
            order: $existing?->order ?? OrderId::fromString(UuidV7::generate()),
            status: ReturnStatus::Received,
            lines: [],
            reason: $existing?->reason,
            locationCode: $command->locationCode,
            receivedAt: new DateTimeImmutable(),
            createdAt: new DateTimeImmutable(),
            disposition: $command->disposition,
            returnReason: null,
        );
        $this->byId[$command->return->value] = $view;

        return $view;
    }

    public function cancel(CancelReturn $command): ReturnView { throw new RuntimeException('unused'); }
    public function find(ReturnId $id): ReturnView { return $this->byId[$id->value]; }
    public function list(ListReturns $query): Page { return new Page(items: [], nextCursor: null); }
}
