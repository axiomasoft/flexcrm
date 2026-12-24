<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Reservations\Contracts\Reservations;
use Commerz\Inventory\Reservations\Data\ExpireReservations;
use Commerz\Inventory\Reservations\Data\ReservationId;
use Commerz\Inventory\Reservations\Data\ReservationLineView;
use Commerz\Inventory\Reservations\Data\ReservationView;
use Commerz\Inventory\Reservations\Enums\ReservationState;
use Commerz\Inventory\Stock\Contracts\StockLevels;
use Commerz\Inventory\Stock\Data\AdjustStock;
use Commerz\Inventory\Stock\Data\CountStock;
use Commerz\Inventory\Stock\Data\ListStockLevels;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Inventory\Stock\Data\SetSafetyStock;
use Commerz\Inventory\Stock\Data\StockLevelView;
use Commerz\Pagination\Page;
use Commerz\Ports\Stock\Data\ConsumeReservation;
use Commerz\Ports\Stock\Data\ReleaseReservation;
use Commerz\Ports\Stock\Data\ReservationResult;
use Commerz\Ports\Stock\Data\ReserveStock;
use Commerz\Sales\Carts\Data\CartView;
use Commerz\Sales\Fulfillments\Contracts\Fulfillments;
use Commerz\Sales\Fulfillments\Data\BookFulfillment;
use Commerz\Sales\Fulfillments\Data\CreateFulfillment;
use Commerz\Sales\Fulfillments\Data\FulfillmentId;
use Commerz\Sales\Fulfillments\Data\FulfillmentView;
use Commerz\Sales\Fulfillments\Data\ListFulfillments;
use Commerz\Sales\Fulfillments\Data\MarkFulfillmentDelivered;
use Commerz\Sales\Fulfillments\Data\ShipFulfillment;
use Commerz\Sales\Fulfillments\Enums\FulfillmentStatus;
use Commerz\Sales\Orders\Contracts\Orders;
use Commerz\Sales\Orders\Data\CancelOrder;
use Commerz\Sales\Orders\Data\CancelOrderLines;
use Commerz\Sales\Orders\Data\DraftOrder;
use Commerz\Sales\Orders\Data\ExpireOrders;
use Commerz\Sales\Orders\Data\ExpireReport;
use Commerz\Sales\Orders\Data\ListOrders;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Data\OrderView;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Quotes\Data\QuoteTotals;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Enums\CartKind;
use Commerz\Sales\Orders\Enums\FulfillmentState;
use Commerz\Sales\Orders\Enums\OrderState;
use Commerz\Sales\Orders\Enums\PaymentState;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\StoreId;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Commerce\Application\Actions\ReconcileStockOrderAction;
use FlexCrm\Modules\Commerce\Application\Dtos\ReconcileStockOrderInput;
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
final class ReconcileStockOrderTest extends TestCase
{
    private const string ACCOUNT_ID = '90000000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '10000000-0000-7000-8000-000000000001';
    private const string ACTOR_A = '20000000-0000-7000-8000-000000000001';
    private const string INCARNATION = '09000000-0000-7000-8000-000000000002';

    private string $database = '';
    private ?PDO $adminPdo = null;
    private ?PDO $runtimePdo = null;
    private ?PostgresConnection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();

        $runId = getenv('FLEXCRM_TEST_RUN_ID') ?: bin2hex(random_bytes(4));
        $this->database = 'flexcrm_test_'.strtolower($runId).'_f73r_'.bin2hex(random_bytes(3));

        $this->adminPdo = $this->connectPdo($this->env('TEST_PGMAINTENANCE_DB', 'postgres'));
        $this->adminPdo->exec('CREATE DATABASE '.$this->database.' TEMPLATE template_flexcrm_v1');

        $this->runtimePdo = $this->connectPdo($this->database);
        $this->runtimePdo->exec('SET ROLE crm_core_runtime');
        $this->setScope(self::COMPANY_A, self::ACTOR_A);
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

    public function testTwoOrdersCompeteForLastUnitAndOnlyOneGetsReservation(): void
    {
        $fake = $this->bindFakeCommerz();
        $warehouse = UuidV7::generate();
        $item = UuidV7::generate();
        $fake->seedStock($item, $warehouse, onHand: 1, reserved: 0, incoming: 3);

        $action = $this->action();

        $order1 = UuidV7::generate();
        $res1 = $action->execute(ReconcileStockOrderInput::fromArray($order1, [
            'warehouseId' => $warehouse,
            'action' => 'reserve',
            'expectedVersion' => 1,
            'lines' => [
                ['orderLineRef' => UuidV7::generate(), 'itemId' => $item, 'quantity' => 1, 'plannedFulfillmentAt' => '2026-12-25T10:00:00+00:00'],
            ],
        ]));
        self::assertSame('succeeded', $res1['state']);
        self::assertSame(1, $res1['stock'][0]['onHand']);
        self::assertSame(0, $res1['stock'][0]['available']);
        self::assertSame(1, $res1['stock'][0]['reserved']);
        self::assertSame(0, $res1['stock'][0]['incoming']);
        self::assertFalse($res1['reservation']['hasAutomaticTtl']);

        // Second order competing for the same last unit must fail
        $order2 = UuidV7::generate();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('insufficient_available_stock');
        $action->execute(ReconcileStockOrderInput::fromArray($order2, [
            'warehouseId' => $warehouse,
            'action' => 'reserve',
            'expectedVersion' => 1,
            'lines' => [
                ['orderLineRef' => UuidV7::generate(), 'itemId' => $item, 'quantity' => 1],
            ],
        ]));
    }

    public function testCheckoutReservationNotDoubleReservedAndPreliminaryTtlExpiresSeparately(): void
    {
        $fake = $this->bindFakeCommerz();
        $warehouse = UuidV7::generate();
        $item = UuidV7::generate();
        $fake->seedStock($item, $warehouse, onHand: 5, reserved: 0, incoming: 0);

        $action = $this->action();
        $orderId = UuidV7::generate();
        $lineRef = UuidV7::generate();

        // Checkout reservation (no automatic TTL)
        $first = $action->execute(ReconcileStockOrderInput::fromArray($orderId, [
            'warehouseId' => $warehouse,
            'action' => 'reserve',
            'expectedVersion' => 1,
            'lines' => [['orderLineRef' => $lineRef, 'itemId' => $item, 'quantity' => 2]],
        ]));
        self::assertSame(1, $first['movementsCreated']);
        self::assertSame(2, $first['stock'][0]['reserved']);
        self::assertFalse($first['reservation']['hasAutomaticTtl']);

        // Re-running reserve for the same order does NOT double-reserve
        $second = $action->execute(ReconcileStockOrderInput::fromArray($orderId, [
            'warehouseId' => $warehouse,
            'action' => 'reserve',
            'expectedVersion' => 1,
            'lines' => [['orderLineRef' => $lineRef, 'itemId' => $item, 'quantity' => 2]],
        ]));
        self::assertSame(0, $second['movementsCreated']);
        self::assertSame('already_reserved', $second['results'][0]['status']);
        self::assertSame(2, $second['stock'][0]['reserved']);

        // Preliminary reservation with explicit TTL expires separately
        $prelimOrder = UuidV7::generate();
        $prelim = $action->execute(ReconcileStockOrderInput::fromArray($prelimOrder, [
            'warehouseId' => $warehouse,
            'action' => 'reserve',
            'expectedVersion' => 1,
            'lines' => [[
                'orderLineRef' => UuidV7::generate(),
                'itemId' => $item,
                'quantity' => 1,
                'expiresAt' => '2026-12-01T00:00:00+00:00',
            ]],
        ]));
        self::assertTrue($prelim['reservation']['hasAutomaticTtl']);
        self::assertSame(3, $prelim['stock'][0]['reserved']);

        // Expire preliminary reservations: checkout reservation (no TTL) remains intact!
        $expiredCount = $fake->expire(new ExpireReservations(limit: 10));
        self::assertSame(1, $expiredCount);
        $level = $fake->level(StockItemId::fromString($item), LocationId::fromString($warehouse));
        self::assertSame(2, $level->reserved);
        self::assertSame(3, $level->available);
    }

    public function testPartialFulfillmentShipServiceLineCancelRemainingAndRepeatReconcile(): void
    {
        $fake = $this->bindFakeCommerz();
        $warehouse = UuidV7::generate();
        $item = UuidV7::generate();
        $serviceItem = UuidV7::generate();
        $orderId = UuidV7::generate();
        $lineRef = UuidV7::generate();
        $serviceLineRef = UuidV7::generate();

        $fake->seedStock($item, $warehouse, onHand: 5, reserved: 0, incoming: 2);
        $fake->seedOrder($orderId, version: 1, reservedQty: 3, itemId: $item, warehouseId: $warehouse);

        $action = $this->action();

        // Reserve 3 units
        $action->execute(ReconcileStockOrderInput::fromArray($orderId, [
            'warehouseId' => $warehouse,
            'action' => 'reserve',
            'expectedVersion' => 1,
            'lines' => [['orderLineRef' => $lineRef, 'itemId' => $item, 'quantity' => 3]],
        ]));

        // Partial fulfillment of 2 physical units + 1 service unit (service creates no movement)
        $fulfillKey = 'fulfill-'.$orderId.'-part1';
        $fulfilled = $action->execute(ReconcileStockOrderInput::fromArray($orderId, [
            'warehouseId' => $warehouse,
            'action' => 'fulfill',
            'expectedVersion' => 1,
            'lines' => [
                ['orderLineRef' => $lineRef, 'itemId' => $item, 'quantity' => 2, 'isService' => false],
                ['orderLineRef' => $serviceLineRef, 'itemId' => $serviceItem, 'quantity' => 1, 'isService' => true],
            ],
        ], $fulfillKey));

        self::assertSame('succeeded', $fulfilled['state']);
        self::assertNotNull($fulfilled['fulfillmentId']);
        self::assertCount(1, $fulfilled['serviceLines']);
        self::assertSame('fulfilled_without_movement', $fulfilled['serviceLines'][0]['status']);
        self::assertSame(3, $fulfilled['stock'][0]['onHand']);
        self::assertSame(1, $fulfilled['stock'][0]['reserved']);

        // Ship the same FulfillmentId
        $shipped = $action->execute(ReconcileStockOrderInput::fromArray($orderId, [
            'warehouseId' => $warehouse,
            'action' => 'ship',
            'expectedVersion' => 1,
            'fulfillmentId' => $fulfilled['fulfillmentId'],
            'carrier' => 'cdek',
            'trackingNumber' => 'TRK-73',
            'lines' => [],
        ]));
        self::assertSame('succeeded', $shipped['state']);
        self::assertSame($fulfilled['fulfillmentId'], $shipped['fulfillmentId']);

        // Orders::expireDue does NOT close a partially fulfilled order
        $expireReport = $fake->expireDue(new ExpireOrders(limit: 10));
        self::assertCount(0, $expireReport->expired);

        // Cancel remaining 1 unit via Orders::cancelLines with expectedVersion check
        $released = $action->execute(ReconcileStockOrderInput::fromArray($orderId, [
            'warehouseId' => $warehouse,
            'action' => 'release_remaining',
            'expectedVersion' => 1,
            'lines' => [['orderLineRef' => $lineRef, 'itemId' => $item, 'quantity' => 1]],
        ]));
        self::assertSame('succeeded', $released['state']);
        self::assertSame(2, $released['orderVersion']);
        self::assertSame(0, $released['stock'][0]['reserved']);
        self::assertSame(3, $released['stock'][0]['available']);

        // Stale expectedVersion returns 409 version_conflict
        try {
            $action->execute(ReconcileStockOrderInput::fromArray($orderId, [
                'warehouseId' => $warehouse,
                'action' => 'release_remaining',
                'expectedVersion' => 1,
                'lines' => [['orderLineRef' => $lineRef, 'itemId' => $item, 'quantity' => 1]],
            ]));
            self::fail('Expected version_conflict');
        } catch (DomainProblem $problem) {
            self::assertSame('commerce.version_conflict', $problem->errorCode);
        }

        // Repeat reconciliation creates 0 movements
        $reconciled = $action->execute(ReconcileStockOrderInput::fromArray($orderId, [
            'warehouseId' => $warehouse,
            'action' => 'reconcile',
            'expectedVersion' => 2,
            'lines' => [['orderLineRef' => $lineRef, 'itemId' => $item, 'quantity' => 0]],
        ]));
        self::assertSame(0, $reconciled['movementsCreated']);
        self::assertSame('reconciled', $reconciled['state']);
    }

    private function action(): ReconcileStockOrderAction
    {
        return new ReconcileStockOrderAction(
            new ReconcileStockOrderRepository($this->scopedPort()),
        );
    }

    private function scopedPort(): ScopedDatabasePort
    {
        $conn = $this->connection;
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT_ID,
            incarnation: self::INCARNATION,
            scopeId: self::COMPANY_A,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [self::COMPANY_A],
            actorId: self::ACTOR_A,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['crm', 'commerce', 'public']),
            binding: new TenantBindingExpectation(
                resourceRef: 'account:'.self::ACCOUNT_ID,
                incarnation: self::INCARNATION,
                recoveryGeneration: str_repeat('a', 32),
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

    private function bindFakeCommerz(): FakeCommerzState
    {
        $state = new FakeCommerzState();
        $container = Container::getInstance();
        $items = $this->createStub(\Commerz\Inventory\Items\Contracts\StockItems::class);
        $items->method('links')->willReturnCallback(static function ($query) {
            $id = $query->item?->value ?? $query->sellable->id;

            return new \Commerz\Pagination\Page([new \Commerz\Inventory\Items\Data\StockLinkView(
                $id, \Commerz\Identity\SellableRef::of('variant', $id),
                \Commerz\Inventory\Items\Data\StockItemId::fromString($id), 'sku', 1,
            )]);
        });
        $container->instance(\Commerz\Inventory\Items\Contracts\StockItems::class, $items);
        $container->instance(StockLevels::class, new FakeStockLevels($state));
        $container->instance(Reservations::class, new FakeReservations($state));
        $container->instance(Fulfillments::class, new FakeFulfillments($state));
        $container->instance(Orders::class, new FakeOrders($state));

        return $state;
    }

    private function setScope(string $companyId, string $actorId): void
    {
        $this->runtimePdo->exec("SET flexcrm.account_id = '".self::ACCOUNT_ID."'");
        $this->runtimePdo->exec("SET flexcrm.company_id = '".$companyId."'");
        $this->runtimePdo->exec("SET flexcrm.visible_company_ids = '{".$companyId."}'");
        $this->runtimePdo->exec("SET flexcrm.company_mode = 'scoped'");
        $this->runtimePdo->exec("SET flexcrm.actor_id = '".$actorId."'");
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

final class FakeCommerzState
{
    /** @var array<string, array{onHand: int, reserved: int, incoming: int, version: int}> */
    public array $levels = [];

    /** @var array<string, array{id: string, demand: string, channel: string, state: ReservationState, generation: int, expiresAt: ?DateTimeImmutable, lines: list<array{item: string, location: string, quantity: int}>}> */
    public array $reservations = [];

    /** @var array<string, array{id: string, orderId: string, status: FulfillmentStatus}> */
    public array $fulfillments = [];

    /** @var array<string, array{version: int, state: OrderState, partialFulfilled: bool, itemId: string, warehouseId: string}> */
    public array $orders = [];

    public function seedStock(string $itemId, string $locationId, int $onHand, int $reserved, int $incoming): void
    {
        $this->levels[$itemId.':'.$locationId] = [
            'onHand' => $onHand,
            'reserved' => $reserved,
            'incoming' => $incoming,
            'version' => 1,
        ];
    }

    public function seedOrder(string $orderId, int $version, int $reservedQty, string $itemId, string $warehouseId): void
    {
        $this->orders[$orderId] = [
            'version' => $version,
            'state' => OrderState::cases()[0],
            'partialFulfilled' => false,
            'itemId' => $itemId,
            'warehouseId' => $warehouseId,
        ];
    }

    public function level(StockItemId $item, LocationId $location): StockLevelView
    {
        return (new FakeStockLevels($this))->level($item, $location);
    }

    public function expire(ExpireReservations $command): int
    {
        return (new FakeReservations($this))->expire($command);
    }

    public function expireDue(ExpireOrders $command): ExpireReport
    {
        return (new FakeOrders($this))->expireDue($command);
    }
}

final readonly class FakeStockLevels implements StockLevels
{
    public function __construct(private FakeCommerzState $state) {}

    public function level(StockItemId $item, LocationId $location): StockLevelView
    {
        $key = $item->value.':'.$location->value;
        $row = $this->state->levels[$key] ?? ['onHand' => 0, 'reserved' => 0, 'incoming' => 0, 'version' => 1];

        return new StockLevelView(
            item: $item,
            sku: 'SKU-1',
            location: $location,
            locationCode: 'WH-1',
            onHand: $row['onHand'],
            reserved: $row['reserved'],
            safetyStock: 0,
            version: $row['version'],
            updatedAt: new DateTimeImmutable(),
        );
    }

    public function list(ListStockLevels $query): Page { return new Page(items: [], nextCursor: null); }
    public function receive(ReceiveStock $command): StockLevelView { return $this->level($command->item, $command->location); }
    public function adjust(AdjustStock $command): StockLevelView { return $this->level($command->item, $command->location); }
    public function count(CountStock $command): StockLevelView { return $this->level($command->item, $command->location); }
    public function setSafetyStock(SetSafetyStock $command): StockLevelView { return $this->level($command->item, $command->location); }
}

final readonly class FakeReservations implements Reservations
{
    public function __construct(private FakeCommerzState $state) {}

    public function reserve(ReserveStock $command): ReservationResult
    {
        $lines = [];
        foreach ($command->lines as $line) {
            $itemId = $line->sellable->id;
            $qty = $line->quantity;
            $matchedKey = null;
            foreach ($this->state->levels as $k => $row) {
                if (str_starts_with($k, $itemId.':')) {
                    $matchedKey = $k;
                    break;
                }
            }
            if ($matchedKey === null) {
                throw new RuntimeException('stock_not_found');
            }
            $available = $this->state->levels[$matchedKey]['onHand'] - $this->state->levels[$matchedKey]['reserved'];
            if ($available < $qty) {
                throw new RuntimeException('insufficient_available_stock');
            }
            $this->state->levels[$matchedKey]['reserved'] += $qty;
            $this->state->levels[$matchedKey]['version']++;
            [, $locId] = explode(':', $matchedKey, 2);
            $lines[] = ['item' => $itemId, 'location' => $locId, 'quantity' => $qty];
        }

        $id = UuidV7::generate();
        $this->state->reservations[$command->demand] = [
            'id' => $id,
            'demand' => $command->demand,
            'channel' => $command->channel->value,
            'state' => ReservationState::Active,
            'generation' => 1,
            'expiresAt' => $command->expiresAt,
            'lines' => $lines,
        ];

        return new ReservationResult(demand: $command->demand, lines: []);
    }

    public function consume(ConsumeReservation $command): void {}
    public function release(ReleaseReservation $command): void {}

    public function find(string $demand): ReservationView
    {
        if (! isset($this->state->reservations[$demand])) {
            throw new RuntimeException('reservation_not_found');
        }
        $r = $this->state->reservations[$demand];

        return new ReservationView(
            id: ReservationId::fromString($r['id']),
            demand: $r['demand'],
            channel: ChannelId::fromString($r['channel']),
            state: $r['state'],
            generation: $r['generation'],
            expiresAt: $r['expiresAt'],
            lines: array_map(
                static fn (array $l) => new ReservationLineView(
                    sellable: new \Commerz\Identity\SellableRef('variant', $l['item']),
                    item: StockItemId::fromString($l['item']),
                    sku: 'SKU-1',
                    location: LocationId::fromString($l['location']),
                    locationCode: 'WH-1',
                    quantityPerUnit: 1,
                    units: $l['quantity'],
                    consumed: 0,
                    released: 0,
                    expired: 0,
                    outstanding: $l['quantity'],
                ),
                $r['lines'],
            ),
        );
    }

    public function expire(ExpireReservations $command): int
    {
        $expired = 0;
        $now = new DateTimeImmutable();
        foreach ($this->state->reservations as $demand => $r) {
            if ($r['state'] === ReservationState::Active && $r['expiresAt'] !== null && $r['expiresAt'] <= $now) {
                $this->state->reservations[$demand]['state'] = ReservationState::Closed;
                foreach ($r['lines'] as $l) {
                    $k = $l['item'].':'.$l['location'];
                    $this->state->levels[$k]['reserved'] = max(0, $this->state->levels[$k]['reserved'] - $l['quantity']);
                }
                $expired++;
            }
        }

        return $expired;
    }
}

final readonly class FakeFulfillments implements Fulfillments
{
    public function __construct(private FakeCommerzState $state) {}

    public function create(CreateFulfillment $command): FulfillmentView
    {
        $fid = UuidV7::generate();
        $qtyTotal = array_sum(array_map(static fn ($l) => $l->quantity, $command->lines));
        $demand = 'order:'.$command->order->value;
        if (isset($this->state->reservations[$demand])) {
            foreach ($this->state->reservations[$demand]['lines'] as &$l) {
                $k = $l['item'].':'.$l['location'];
                $consume = min($l['quantity'], $qtyTotal);
                $l['quantity'] -= $consume;
                $this->state->levels[$k]['onHand'] -= $consume;
                $this->state->levels[$k]['reserved'] -= $consume;
            }
            unset($l);
        }
        if (isset($this->state->orders[$command->order->value])) {
            $this->state->orders[$command->order->value]['partialFulfilled'] = true;
        }
        $this->state->fulfillments[$fid] = [
            'id' => $fid,
            'orderId' => $command->order->value,
            'status' => FulfillmentStatus::Created,
        ];

        return new FulfillmentView(
            id: FulfillmentId::fromString($fid),
            order: $command->order,
            status: FulfillmentStatus::Created,
            lines: [],
            locationCode: $command->locationCode,
            carrier: null,
            methodCode: null,
            tracking: null,
            labelRef: null,
            shippedAt: null,
            deliveredAt: null,
            createdAt: new DateTimeImmutable(),
        );
    }

    public function ship(ShipFulfillment $command): FulfillmentView
    {
        $this->state->fulfillments[$command->fulfillment->value]['status'] = FulfillmentStatus::Shipped;
        $f = $this->state->fulfillments[$command->fulfillment->value];

        return new FulfillmentView(
            id: $command->fulfillment,
            order: OrderId::fromString($f['orderId']),
            status: FulfillmentStatus::Shipped,
            lines: [],
            locationCode: null,
            carrier: $command->carrier,
            methodCode: null,
            tracking: $command->tracking,
            labelRef: null,
            shippedAt: new DateTimeImmutable(),
            deliveredAt: null,
            createdAt: new DateTimeImmutable(),
        );
    }

    public function find(FulfillmentId $id): FulfillmentView
    {
        $f = $this->state->fulfillments[$id->value];

        return new FulfillmentView(
            id: $id,
            order: OrderId::fromString($f['orderId']),
            status: $f['status'],
            lines: [],
            locationCode: null,
            carrier: null,
            methodCode: null,
            tracking: null,
            labelRef: null,
            shippedAt: null,
            deliveredAt: null,
            createdAt: new DateTimeImmutable(),
        );
    }

    public function list(ListFulfillments $query): Page { return new Page(items: [], nextCursor: null); }
    public function book(BookFulfillment $command): FulfillmentView { throw new RuntimeException('unused'); }
    public function markDelivered(MarkFulfillmentDelivered $command): FulfillmentView { throw new RuntimeException('unused'); }
}

final readonly class FakeOrders implements Orders
{
    public function __construct(private FakeCommerzState $state) {}

    public function find(OrderId $id): OrderView
    {
        $o = $this->state->orders[$id->value];
        $currency = Currency::of('RUB');
        $zero = Money::ofMinor(0, $currency);

        return new OrderView(
            id: $id,
            number: 'ORD-1',
            store: StoreId::fromString('00000000-0000-7000-8000-000000000001'),
            channel: ChannelId::fromString('00000000-0000-7000-8000-000000000001'),
            cart: CartId::fromString('00000000-0000-7000-8000-000000000001'),
            origin: CartKind::cases()[0],
            state: $o['state'],
            paymentState: PaymentState::Paid,
            fulfillmentState: $o['partialFulfilled'] ? FulfillmentState::PartiallyFulfilled : FulfillmentState::Unfulfilled,
            cancelReason: null,
            currency: $currency,
            locale: 'ru-RU',
            customer: null,
            customerGroups: [],
            customerEmail: null,
            customerName: null,
            lines: [],
            orderAdjustments: [],
            delivery: null,
            deliveryAdjustments: [],
            deliveryTaxLines: [],
            totals: new QuoteTotals(
                subtotal: $zero,
                discountTotal: $zero,
                deliveryTotal: $zero,
                taxTotal: $zero,
                total: $zero,
                dueNowAmount: $zero,
                remainingBalanceAmount: $zero,
            ),
            amountDue: $zero,
            authorized: $zero,
            captured: $zero,
            refunded: $zero,
            codes: [],
            shippingAddress: null,
            billingAddress: null,
            quoteFingerprint: 'fp-1',
            paymentDueAt: null,
            placedAt: new DateTimeImmutable(),
            completedAt: null,
            cancelledAt: null,
            version: $o['version'],
        );
    }

    public function cancelLines(CancelOrderLines $command): OrderView
    {
        $oid = $command->order->value;
        $qty = array_sum(array_map(static fn ($l) => $l->quantity, $command->lines));
        $demand = 'order:'.$oid;
        if (isset($this->state->reservations[$demand])) {
            foreach ($this->state->reservations[$demand]['lines'] as &$l) {
                $k = $l['item'].':'.$l['location'];
                $rel = min($l['quantity'], $qty);
                $l['quantity'] -= $rel;
                $this->state->levels[$k]['reserved'] = max(0, $this->state->levels[$k]['reserved'] - $rel);
            }
            unset($l);
        }
        $this->state->orders[$oid]['version']++;

        return $this->find($command->order);
    }

    public function expireDue(ExpireOrders $command): ExpireReport
    {
        $expired = [];
        foreach ($this->state->orders as $oid => $o) {
            if (! $o['partialFulfilled']) {
                $expired[] = OrderId::fromString($oid);
            }
        }

        return new ExpireReport(expired: $expired, skipped: count($this->state->orders) - count($expired));
    }

    public function list(ListOrders $query): Page { return new Page(items: [], nextCursor: null); }
    public function draft(DraftOrder $command): CartView { throw new RuntimeException('unused'); }
    public function findByNumber(StoreId $store, string $number): OrderView { throw new RuntimeException('unused'); }
    public function history(OrderId $id): array { return []; }
    public function cancel(CancelOrder $command): OrderView { throw new RuntimeException('unused'); }
    public function erasePersonalData(\Commerz\Identity\CustomerRef $customer): int { return 0; }
}
