<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Movements\Contracts\Movements;
use Commerz\Inventory\Movements\Data\ListMovements;
use Commerz\Inventory\Movements\Data\MovementView;
use Commerz\Inventory\Stock\Contracts\StockLevels;
use Commerz\Inventory\Stock\Data\AdjustStock;
use Commerz\Inventory\Stock\Data\CountStock;
use Commerz\Inventory\Stock\Data\ListStockLevels;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Inventory\Stock\Data\SetSafetyStock;
use Commerz\Inventory\Stock\Data\StockLevelView;
use Commerz\Inventory\Stock\Enums\MovementKind;
use Commerz\Inventory\Transfers\Contracts\Transfers;
use Commerz\Inventory\Transfers\Data\CancelTransfer;
use Commerz\Inventory\Transfers\Data\CreateTransfer;
use Commerz\Inventory\Transfers\Data\DispatchTransfer;
use Commerz\Inventory\Transfers\Data\ListTransfers;
use Commerz\Inventory\Transfers\Data\ReceiveTransfer;
use Commerz\Inventory\Transfers\Data\TransferId;
use Commerz\Inventory\Transfers\Data\TransferView;
use Commerz\Inventory\Transfers\Enums\TransferState;
use Commerz\Pagination\Page;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Commerce\Application\Dtos\PostStockDocumentInput;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\CommerzStockDocuments;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\StockPostOperationWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\StockReceiveOperationWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\StockReverseOperationWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

if (is_file(dirname(__DIR__, 3).'/vendor/autoload.php')) {
    require_once dirname(__DIR__, 3).'/vendor/autoload.php';
}

#[Group('integration')]
final class PostStockDocumentTest extends TestCase
{
    private const string COMPANY_A = '0194f3a0-0001-7000-8000-000000000001';
    private const string COMPANY_B = '0194f3a0-0007-7000-8000-000000000008';

    private string $database = '';
    private ?PDO $adminPdo = null;
    private ?PDO $runtimePdo = null;
    private ?PostgresConnection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();

        $runId = getenv('FLEXCRM_TEST_RUN_ID') ?: bin2hex(random_bytes(4));
        $this->database = 'flexcrm_test_'.strtolower($runId).'_f72_'.bin2hex(random_bytes(3));

        $this->adminPdo = $this->connectPdo($this->env('TEST_PGMAINTENANCE_DB', 'postgres'));
        $this->adminPdo->exec('CREATE DATABASE '.$this->database.' TEMPLATE template_flexcrm_v1');

        $dbAdmin = $this->connectPdo($this->database);
        $migrationSql = $this->extractMigrationSql();
        $dbAdmin->exec('SET ROLE crm_core_owner;');
        $dbAdmin->exec($migrationSql);
        $dbAdmin = null;

        $this->runtimePdo = $this->connectPdo($this->database);
        $this->runtimePdo->exec('SET ROLE crm_core_runtime');
        $this->setCompanyScope(self::COMPANY_A);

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

    public function testPostInputKeepsExactIntegerRevisionAndConfirmation(): void
    {
        $input = PostStockDocumentInput::fromArray([
            'expectedVersion' => 2,
            'inventoryRevision' => 'stock-7',
            'confirmVariance' => true,
        ]);

        self::assertSame(2, $input->expectedVersion);
        self::assertSame('stock-7', $input->inventoryRevision);
        self::assertTrue($input->confirmVariance);
    }

    public function testOperationWorkersUseIndependentStableKinds(): void
    {
        foreach ([
            [StockPostOperationWorker::class, 'commerce.stock.post'],
            [StockReceiveOperationWorker::class, 'commerce.stock.receive'],
            [StockReverseOperationWorker::class, 'commerce.stock.reverse'],
        ] as [$class, $kind]) {
            $reflection = new \ReflectionClass($class);
            $method = $reflection->getMethod('kind');
            self::assertSame('string', $method->getReturnType()?->getName());
            self::assertSame($kind, $reflection->newInstanceWithoutConstructor()->kind());
        }
    }

    public function testReceiptLifecycleAndImmutabilityOnPg19(): void
    {
        $repo = $this->repository(self::COMPANY_A);
        $store = ['store_id' => UuidV7::generate()];
        $warehouse = UuidV7::generate();
        $item = UuidV7::generate();

        $draft = $repo->create($store, [
            'kind' => 'receipt',
            'warehouseId' => $warehouse,
            'basisRef' => 'INV-2026-001',
            'lines' => [
                ['item_id' => $item, 'quantity_units' => 10, 'unit' => 'pcs'],
            ],
        ]);

        self::assertSame('draft', $draft['state']);
        self::assertSame('receipt', $draft['kind']);
        self::assertCount(1, $draft['lines']);
        self::assertNull($draft['lines'][0]['from_location_id']);
        self::assertSame($warehouse, $draft['lines'][0]['to_location_id']);

        $opId = UuidV7::generate();
        $repo->markPending($draft['id'], 'dispatch');
        $pending = $repo->markIntent($draft['id'], 'dispatch', $opId);
        self::assertSame('posting', $pending['state']);
        self::assertSame('pending', $pending['dispatch_state']);
        self::assertSame($opId, $pending['dispatch_operation_id']);

        $ref = 'crm-stock:'.$draft['id'].':1';
        $repo->settle($draft['id'], 'dispatch', 'confirmed', [1 => $ref]);
        $posted = $repo->find($draft['id']);

        self::assertSame('posted', $posted['state']);
        self::assertNotNull($posted['posted_at']);
        self::assertNotNull($posted['dispatched_at']);
        self::assertSame('applied', $posted['lines'][0]['state']);
        self::assertSame($ref, $posted['lines'][0]['receipt_ref']);
        self::assertNull($posted['lines'][0]['transfer_id']);

        try {
            $repo->update($draft['id'], ['expectedVersion' => (int) $posted['version'], 'basisRef' => 'MUTATED']);
            self::fail('Expected immutable posted document to reject update.');
        } catch (DomainProblem $problem) {
            self::assertSame('Posted stock document lines are immutable.', $problem->getMessage());
        }
    }

    public function testTransferDispatchReceiveAndTenantRlsOnPg19(): void
    {
        $repo = $this->repository(self::COMPANY_A);
        $store = ['store_id' => UuidV7::generate()];
        $whSource = UuidV7::generate();
        $whTarget = UuidV7::generate();
        $item = UuidV7::generate();

        $draft = $repo->create($store, [
            'kind' => 'transfer',
            'warehouseId' => $whSource,
            'targetWarehouseId' => $whTarget,
            'lines' => [
                ['item_id' => $item, 'quantity_units' => 3, 'unit' => 'pcs'],
            ],
        ]);

        self::assertSame('draft', $draft['state']);
        self::assertSame($whSource, $draft['lines'][0]['from_location_id']);
        self::assertSame($whTarget, $draft['lines'][0]['to_location_id']);

        $dispatchOp = UuidV7::generate();
        $transferId = UuidV7::generate();
        $repo->markPending($draft['id'], 'dispatch');
        $repo->markIntent($draft['id'], 'dispatch', $dispatchOp);
        $repo->settle($draft['id'], 'dispatch', 'confirmed', [1 => $transferId]);

        $inTransit = $repo->find($draft['id']);
        self::assertSame('in_transit', $inTransit['state']);
        self::assertNotNull($inTransit['dispatched_at']);
        self::assertNull($inTransit['received_at']);
        self::assertSame($transferId, $inTransit['lines'][0]['transfer_id']);

        $receiveOp = UuidV7::generate();
        $repo->markPending($draft['id'], 'receive');
        $repo->markIntent($draft['id'], 'receive', $receiveOp);
        $repo->settle($draft['id'], 'receive', 'confirmed', [1 => $transferId]);

        $completed = $repo->find($draft['id']);
        self::assertSame('posted', $completed['state']);
        self::assertNotNull($completed['received_at']);
        self::assertNotNull($completed['posted_at']);

        // RLS: company B cannot see company A's documents.
        $this->setCompanyScope(self::COMPANY_B);
        $repoB = $this->repository(self::COMPANY_B);
        self::assertSame([], $repoB->list($store));

        // No DELETE grant for crm_core_runtime.
        $this->setCompanyScope(self::COMPANY_A);
        try {
            $this->runtimePdo?->exec('DELETE FROM commerce.stock_documents');
            self::fail('Expected DELETE to be denied for crm_core_runtime.');
        } catch (PDOException $e) {
            self::assertSame('42501', $e->getCode());
        }
    }

    public function testCommerzStockDocumentsUsesTypedInventoryContracts(): void
    {
        $received = [];
        $adjusted = [];
        $createdTransfers = [];
        $dispatchedTransfers = [];
        $receivedTransfers = [];
        $listedMovements = [];
        $transferUuid = UuidV7::generate();

        $stockLevels = new class($received, $adjusted) implements StockLevels {
            public function __construct(public array &$received, public array &$adjusted) {}
            public function receive(ReceiveStock $command): StockLevelView
            {
                $this->received[] = $command;
                return new StockLevelView($command->item, 'SKU-1', $command->location, 'WH-1', $command->quantity, 0, 0, 1, new DateTimeImmutable());
            }
            public function adjust(AdjustStock $command): StockLevelView
            {
                $this->adjusted[] = $command;
                return new StockLevelView($command->item, 'SKU-1', $command->location, 'WH-1', 0, 0, 0, 2, new DateTimeImmutable());
            }
            public function count(CountStock $command): StockLevelView { throw new \LogicException('unused'); }
            public function setSafetyStock(SetSafetyStock $command): StockLevelView { throw new \LogicException('unused'); }
            public function level(StockItemId $item, LocationId $location): StockLevelView { throw new \LogicException('unused'); }
            public function list(ListStockLevels $query): Page { throw new \LogicException('unused'); }
        };

        $transfers = new class($createdTransfers, $dispatchedTransfers, $receivedTransfers, $transferUuid) implements Transfers {
            public function __construct(
                public array &$created,
                public array &$dispatched,
                public array &$received,
                private string $transferUuid,
            ) {}
            public function create(CreateTransfer $command): TransferView
            {
                $this->created[] = $command;
                return new TransferView(TransferId::fromString($this->transferUuid), $command->from, 'WH-1', $command->to, 'WH-2', TransferState::Draft, $command->reference, [], null, null);
            }
            public function dispatch(DispatchTransfer $command): TransferView
            {
                $this->dispatched[] = $command;
                return new TransferView($command->transfer, LocationId::fromString(UuidV7::generate()), 'WH-1', LocationId::fromString(UuidV7::generate()), 'WH-2', TransferState::InTransit, null, [], new DateTimeImmutable(), null);
            }
            public function receive(ReceiveTransfer $command): TransferView
            {
                $this->received[] = $command;
                return new TransferView($command->transfer, LocationId::fromString(UuidV7::generate()), 'WH-1', LocationId::fromString(UuidV7::generate()), 'WH-2', TransferState::Completed, null, [], new DateTimeImmutable(), new DateTimeImmutable());
            }
            public function cancel(CancelTransfer $command): TransferView { throw new \LogicException('unused'); }
            public function find(TransferId $id): TransferView
            {
                return new TransferView($id, LocationId::fromString(UuidV7::generate()), 'WH-1', LocationId::fromString(UuidV7::generate()), 'WH-2', TransferState::InTransit, null, [], new DateTimeImmutable(), null);
            }
            public function list(ListTransfers $query): Page { throw new \LogicException('unused'); }
        };

        $movements = new class($listedMovements) implements Movements {
            public function __construct(public array &$listed) {}
            public function list(ListMovements $query): Page
            {
                $this->listed[] = $query;
                return new Page([
                    new MovementView(42, StockItemId::fromString(UuidV7::generate()), LocationId::fromString(UuidV7::generate()), 'WH-1', MovementKind::Receipt, 10, 10, $query->reference, null, null, new DateTimeImmutable()),
                ], null);
            }
        };

        $container = new Container();
        $container->instance(StockLevels::class, $stockLevels);
        $container->instance(Transfers::class, $transfers);
        $container->instance(Movements::class, $movements);
        Container::setInstance($container);

        $adapter = new CommerzStockDocuments($this->repository(self::COMPANY_A));
        $docId = UuidV7::generate();
        $itemId = UuidV7::generate();
        $wh1 = UuidV7::generate();
        $wh2 = UuidV7::generate();

        $receiptRes = $adapter->apply([
            'id' => $docId,
            'kind' => 'receipt',
            'lines' => [['line_no' => 1, 'item_id' => $itemId, 'to_location_id' => $wh1, 'quantity_units' => 10]],
        ], 'dispatch');
        self::assertSame('crm-stock:'.$docId.':1', $receiptRes['refs'][1]);
        self::assertCount(1, $received);
        self::assertSame(10, $received[0]->quantity);

        $dispatchRes = $adapter->apply([
            'id' => $docId,
            'kind' => 'transfer',
            'lines' => [['line_no' => 1, 'item_id' => $itemId, 'from_location_id' => $wh1, 'to_location_id' => $wh2, 'quantity_units' => 3]],
        ], 'dispatch');
        self::assertSame($transferUuid, $dispatchRes['refs'][1]);
        self::assertCount(1, $createdTransfers);
        self::assertCount(1, $dispatchedTransfers);

        $receiveRes = $adapter->apply([
            'id' => $docId,
            'kind' => 'transfer',
            'lines' => [['line_no' => 1, 'item_id' => $itemId, 'from_location_id' => $wh1, 'to_location_id' => $wh2, 'quantity_units' => 3, 'transfer_id' => $transferUuid]],
        ], 'receive');
        self::assertSame($transferUuid, $receiveRes['refs'][1]);
        self::assertCount(1, $receivedTransfers);

        $reverseRes = $adapter->apply([
            'id' => $docId,
            'kind' => 'receipt',
            'reversal_reason' => 'duplicate',
            'lines' => [['line_no' => 1, 'item_id' => $itemId, 'to_location_id' => $wh1, 'quantity_units' => 10]],
        ], 'reverse');
        self::assertSame('42', $reverseRes['refs'][1]);
        self::assertCount(1, $listedMovements);
        self::assertCount(1, $adjusted);
        self::assertSame(-10, $adjusted[0]->delta);
    }

    private function repository(string $companyId): PostStockDocumentRepository
    {
        $conn = $this->connection;
        self::assertNotNull($conn);
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: '0194f3a0-0000-7000-8000-000000000001',
            incarnation: '1',
            scopeId: $companyId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$companyId],
            actorId: '0194f3a0-0000-7000-8000-000000000002',
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['commerce', 'public']),
        );

        $port = new class($conn, $scope) implements ScopedDatabasePort {
            public function __construct(
                private Connection $conn,
                private ScopeContext $scope,
            ) {}
            public function run(callable $fn): mixed { return $fn(); }
            public function isActive(): bool { return true; }
            public function connection(): Connection { return $this->conn; }
            public function scope(): ScopeContext { return $this->scope; }
        };

        return new PostStockDocumentRepository($port);
    }

    private function setCompanyScope(string $companyId): void
    {
        $this->runtimePdo?->exec("SELECT set_config('flexcrm.company_id', '{$companyId}', false)");
        $this->runtimePdo?->exec("SELECT set_config('flexcrm.visible_company_ids', '{{$companyId}}', false)");
    }

    private function connectPdo(string $database): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $this->env('TEST_PGHOST', 'flexcrm-crmfunc-pg19'),
            $this->env('TEST_PGPORT', '5432'),
            $database,
        );

        return new PDO($dsn, $this->env('TEST_PGUSER', 'postgres'), $this->env('TEST_PGPASSWORD', 'postgres'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    private function env(string $key, string $default): string
    {
        $value = getenv($key);
        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function extractMigrationSql(): string
    {
        $path = dirname(__DIR__, 3).'/database/migrations/2026_12_18_001072_expand_stock_documents.php';
        $source = file_get_contents($path);
        self::assertIsString($source);
        $matched = preg_match("/<<<'SQL'\n(.*?)\nSQL\);/s", $source, $matches);
        self::assertSame(1, $matched, 'Could not extract SQL from F7.2 migration.');

        return $matches[1];
    }
}
