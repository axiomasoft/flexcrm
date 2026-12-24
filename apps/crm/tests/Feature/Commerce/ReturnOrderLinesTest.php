<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Operations\CrmOperationIntentRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Returns\OrderReturnsAdapter;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\RefundAdapter;
use Commerz\Money\Money;
use Commerz\Pagination\Page;
use Commerz\Sales\Payments\Data\PaymentId;
use Commerz\Sales\Refunds\Contracts\Refunds;
use Commerz\Sales\Refunds\Data\IssueRefund;
use Commerz\Sales\Refunds\Data\ListRefunds;
use Commerz\Sales\Refunds\Data\ReconcileRefund;
use Commerz\Sales\Refunds\Data\RecordRefundEvent;
use Commerz\Sales\Refunds\Data\RefundEventResult;
use Commerz\Sales\Refunds\Data\RefundId;
use Commerz\Sales\Refunds\Data\RefundView;
use Commerz\Sales\Refunds\Enums\RefundStatus;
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
use FlexCrm\Modules\Commerce\Application\Actions\ReceiveOrderReturnAction;
use FlexCrm\Modules\Commerce\Application\Actions\ReturnOrderLinesAction;
use FlexCrm\Modules\Commerce\Application\Dtos\ReturnOrderLinesInput;
use FlexCrm\Modules\Commerce\Application\Queries\ListOrderReturnsQuery;
use FlexCrm\Modules\Commerce\Application\Services\OrderReturnCoordinator;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\SimulatedPaymentGateway;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ReconcileStockOrderRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ReturnOrderLinesRepository;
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
final class ReturnOrderLinesTest extends TestCase
{
    private const string ACCOUNT_ID = '90000000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '10000000-0000-7000-8000-000000000001';
    private const string ACTOR_1 = '20000000-0000-7000-8000-000000000001';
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
        $this->database = 'flexcrm_test_'.strtolower($runId).'_f84ret_'.bin2hex(random_bytes(3));

        $this->adminPdo = $this->connectPdo($this->env('TEST_PGMAINTENANCE_DB', 'postgres'));
        $this->adminPdo->exec('CREATE DATABASE '.$this->database.' TEMPLATE template_flexcrm_v1');

        $dbAdmin = $this->connectPdo($this->database);
        $dbAdmin->exec(
            "INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation) VALUES (true, 'tenant.binding/1', 'tenant-postgres', 'account:".self::ACCOUNT_ID."', '".self::INCARNATION."', '".self::GENERATION."') ON CONFLICT (singleton) DO UPDATE SET resource_ref = EXCLUDED.resource_ref, incarnation = EXCLUDED.incarnation, recovery_generation = EXCLUDED.recovery_generation;"
        );
        $dbAdmin->exec('SET ROLE crm_core_owner;');
        $dbAdmin->exec($this->extractReturnProjectionSql());
        $dbAdmin = null;

        $this->runtimePdo = $this->connectPdo($this->database);
        $this->runtimePdo->exec('SET SESSION AUTHORIZATION crm_core_runtime');
        $this->setActorScope($this->runtimePdo, self::COMPANY_A, self::ACTOR_1);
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

    public function testPartialReturnRequestsAndReceivesWithoutRestockIntoInspection(): void
    {
        $fakeReturns = $this->bindFakeReturns();
        $fakeRefunds = $this->makeFakeRefunds();
        [$coordinator, $returnRepo] = $this->makeServices();

        $orderId = UuidV7::generate();
        $lineId = UuidV7::generate();
        $paymentId = UuidV7::generate();
        $ref = UuidV7::generate();

        $action = new ReturnOrderLinesAction($coordinator, $returnRepo, new RefundAdapter($fakeRefunds));
        $input = ReturnOrderLinesInput::fromArray($orderId, [
            'returnRequestRef' => $ref,
            'lines' => [['orderLineId' => $lineId, 'quantity' => 1, 'reason' => 'damaged']],
            'refundAmountMinor' => 4000,
            'currency' => 'RUB',
            'paymentId' => $paymentId,
        ]);

        $res = $action->execute($input, [$lineId => 3], 12000);
        self::assertSame('return_requested', $res['goodsStatus']);
        self::assertSame('pending', $res['moneyStatus']);
        self::assertSame('awaiting_receipt', $res['stockStatus']);
        self::assertNotNull($res['return']['returnId']);
        self::assertNotNull($res['refund']['operationId']);

        // List remaining returnable quantity: 3 shipped - 1 returned = 2 remaining.
        $list = new ListOrderReturnsQuery(new OrderReturnsAdapter($fakeReturns), $returnRepo);
        $listed = $list->execute($orderId, [$lineId => 3]);
        self::assertSame(2, $listed['remainingReturnableByLine'][strtolower($lineId)]);
        self::assertSame(4000, $listed['openRefundAmountMinor']);

        // Receive without restock -> goes to inspection, not available stock.
        $receive = new ReceiveOrderReturnAction($coordinator);
        $received = $receive->execute(
            orderId: $orderId,
            returnRequestRef: $ref,
            returnId: $res['return']['returnId'],
            lines: [['orderLineId' => $lineId, 'quantity' => 1, 'restock' => false, 'reason' => 'damaged']],
        );
        self::assertSame('inspection', $received['placement']);
        self::assertSame('in_inspection', $received['stockStatus']);
        self::assertSame('returned', $received['goodsStatus']);
    }

    public function testTwoPartialReturnsCannotExceedShippedQuantityOrPaidAmount(): void
    {
        $this->bindFakeReturns();
        $fakeRefunds = $this->makeFakeRefunds();
        [$coordinator, $returnRepo] = $this->makeServices();

        $orderId = UuidV7::generate();
        $lineId = UuidV7::generate();
        $paymentId = UuidV7::generate();

        $action = new ReturnOrderLinesAction($coordinator, $returnRepo, new RefundAdapter($fakeRefunds));

        // First partial return: 2 of 3 units, 6000 of 10000 minor.
        $first = $action->execute(
            ReturnOrderLinesInput::fromArray($orderId, [
                'returnRequestRef' => UuidV7::generate(),
                'lines' => [['orderLineId' => $lineId, 'quantity' => 2, 'reason' => 'partial_1']],
                'refundAmountMinor' => 6000,
                'currency' => 'RUB',
                'paymentId' => $paymentId,
            ]),
            [$lineId => 3],
            10000,
        );
        self::assertNotNull($first['return']['returnId']);

        // Second partial return requesting 2 units (2 + 2 = 4 > 3 shipped) MUST fail.
        try {
            $action->execute(
                ReturnOrderLinesInput::fromArray($orderId, [
                    'returnRequestRef' => UuidV7::generate(),
                    'lines' => [['orderLineId' => $lineId, 'quantity' => 2, 'reason' => 'overflow_qty']],
                    'refundAmountMinor' => 2000,
                    'currency' => 'RUB',
                    'paymentId' => $paymentId,
                ]),
                [$lineId => 3],
                10000,
            );
            self::fail('Expected return quantity overflow to be rejected.');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.return_quantity_exceeded', $e->errorCode);
        }

        // Second partial return requesting 1 unit but 5000 minor (6000 + 5000 = 11000 > 10000 paid) MUST fail.
        try {
            $action->execute(
                ReturnOrderLinesInput::fromArray($orderId, [
                    'returnRequestRef' => UuidV7::generate(),
                    'lines' => [['orderLineId' => $lineId, 'quantity' => 1, 'reason' => 'overflow_money']],
                    'refundAmountMinor' => 5000,
                    'currency' => 'RUB',
                    'paymentId' => $paymentId,
                ]),
                [$lineId => 3],
                10000,
            );
            self::fail('Expected refund amount overflow to be rejected.');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.refund_amount_exceeded', $e->errorCode);
        }

        // Valid second partial return: 1 remaining unit, 4000 remaining minor -> succeeds!
        $second = $action->execute(
            ReturnOrderLinesInput::fromArray($orderId, [
                'returnRequestRef' => UuidV7::generate(),
                'lines' => [['orderLineId' => $lineId, 'quantity' => 1, 'reason' => 'partial_2']],
                'refundAmountMinor' => 4000,
                'currency' => 'RUB',
                'paymentId' => $paymentId,
            ]),
            [$lineId => 3],
            10000,
        );
        self::assertNotNull($second['return']['returnId']);
        self::assertSame(10000, $returnRepo->openRefundAmountMinor($orderId));
    }

    /**
     * @return array{0: OrderReturnCoordinator, 1: ReturnOrderLinesRepository}
     */
    private function makeServices(): array
    {
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT_ID,
            incarnation: self::INCARNATION,
            scopeId: self::COMPANY_A,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [self::COMPANY_A],
            actorId: self::ACTOR_1,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['crm', 'commerce', 'public']),
            binding: new TenantBindingExpectation(
                resourceRef: 'account:'.self::ACCOUNT_ID,
                incarnation: self::INCARNATION,
                recoveryGeneration: self::GENERATION,
            ),
        );
        $conn = $this->connection;
        $port = new readonly class($conn, $scope) implements ScopedDatabasePort
        {
            public function __construct(private Connection $conn, private ScopeContext $scope) {}
            public function run(callable $callback, ?SchemaSearchPath $searchPath = null): mixed { return $callback(); }
            public function connection(): Connection { return $this->conn; }
            public function scope(): ScopeContext { return $this->scope; }
            public function isActive(): bool { return true; }
        };

        $jcs = new JcsCanonicalizer();
        $intents = new CrmOperationIntentRepository($port, $jcs);
        $stockRepo = new ReconcileStockOrderRepository($port);
        $coordinator = new OrderReturnCoordinator($intents, $stockRepo, $jcs);
        $returnRepo = new ReturnOrderLinesRepository($port, $intents);

        return [$coordinator, $returnRepo];
    }

    private function bindFakeReturns(): Returns
    {
        $fake = new class implements Returns
        {
            /** @var list<ReturnView> */
            private array $items = [];

            public function request(RequestReturn $command): ReturnView
            {
                $now = new DateTimeImmutable();
                $view = new ReturnView(
                    id: ReturnId::fromString(UuidV7::generate()),
                    order: $command->order,
                    status: ReturnStatus::Requested,
                    lines: $command->lines,
                    reason: $command->reason,
                    disposition: null,
                    locationCode: null,
                    createdAt: $now,
                    receivedAt: null,
                );
                $this->items[] = $view;

                return $view;
            }

            public function receive(ReceiveReturn $command): ReturnView
            {
                $now = new DateTimeImmutable();

                return new ReturnView(
                    id: $command->return,
                    order: \Commerz\Sales\Orders\Data\OrderId::fromString(UuidV7::generate()),
                    status: ReturnStatus::Received,
                    lines: $command->restock,
                    reason: null,
                    disposition: $command->disposition,
                    locationCode: $command->locationCode,
                    createdAt: $now,
                    receivedAt: $now,
                );
            }

            public function cancel(CancelReturn $command): ReturnView { throw new RuntimeException('unused'); }
            public function find(ReturnId $id): ReturnView { throw new RuntimeException('unused'); }
            public function list(ListReturns $query): Page { return new Page($this->items, null, false); }
        };

        $container = Container::getInstance();
        $container->instance(Returns::class, $fake);

        return $fake;
    }

    private function makeFakeRefunds(): Refunds
    {
        return new class implements Refunds
        {
            public function issue(IssueRefund $command): RefundView
            {
                $now = new DateTimeImmutable();

                return new RefundView(
                    id: RefundId::fromString(UuidV7::generate()),
                    order: $command->order,
                    payment: $command->payment ?? PaymentId::fromString(UuidV7::generate()),
                    return: $command->return,
                    gateway: SimulatedPaymentGateway::GATEWAY_CODE,
                    reference: 'REF-1',
                    externalId: 'ext-ref-1',
                    status: RefundStatus::Pending,
                    amount: $command->amount,
                    reason: $command->reason,
                    attempts: 1,
                    errorCode: null,
                    errorMessage: null,
                    createdAt: $now,
                    updatedAt: $now,
                );
            }

            public function recordEvent(RecordRefundEvent $command): RefundEventResult { throw new RuntimeException('unused'); }
            public function reconcile(ReconcileRefund $command): RefundView { throw new RuntimeException('unused'); }
            public function find(RefundId $id): RefundView { throw new RuntimeException('unused'); }
            public function list(ListRefunds $query): Page { return new Page([], null, false); }
        };
    }

    private function extractReturnProjectionSql(): string
    {
        $path = dirname(__DIR__, 3).'/database/migrations/2026_12_18_001073_read_commerce_order_return.php';
        $source = file_get_contents($path);
        if (! is_string($source) || ! preg_match("/<<<'SQL'\n(.*?)\nSQL\);/s", $source, $m)) {
            throw new RuntimeException('Cannot extract SQL from 2026_12_18_001073_read_commerce_order_return.php');
        }

        return $m[1];
    }

    private function setActorScope(PDO $pdo, string $companyId, string $actorId): void
    {
        $pdo->exec("SET flexcrm.account_id = '".self::ACCOUNT_ID."'");
        $pdo->exec("SET flexcrm.company_id = '".$companyId."'");
        $pdo->exec("SET flexcrm.visible_company_ids = '{".$companyId."}'");
        $pdo->exec("SET flexcrm.company_mode = 'scoped'");
        $pdo->exec("SET flexcrm.actor_id = '".$actorId."'");
    }

    private function connectPdo(string $dbName): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $this->env('TEST_PGHOST', 'flexcrm-crmfunc-pg19'),
            $this->env('TEST_PGPORT', '5432'),
            $dbName,
        );
        $pdo = new PDO($dsn, $this->env('TEST_PGUSER', 'postgres'), $this->env('TEST_PGPASSWORD', 'postgres'));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    private function env(string $key, string $default): string
    {
        $v = getenv($key);

        return is_string($v) && $v !== '' ? $v : $default;
    }
}
