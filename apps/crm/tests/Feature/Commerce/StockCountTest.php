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
use Commerz\Pagination\Page;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Commerce\Application\Actions\PreviewStockVarianceAction;
use FlexCrm\Modules\Commerce\Application\Actions\SaveStockDocumentAction;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\CommerzStockDocuments;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

if (is_file(dirname(__DIR__, 3).'/vendor/autoload.php')) {
    require_once dirname(__DIR__, 3).'/vendor/autoload.php';
} elseif (is_file('/opt/flexcrm/apps/crm/vendor/autoload.php')) {
    require_once '/opt/flexcrm/apps/crm/vendor/autoload.php';
}
spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexCrm\\Modules\\Commerce\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    $path = dirname(__DIR__, 5).'/modules/crm/Commerce/src/'.$relative;
    if (is_file($path)) {
        require_once $path;
    }
}, true, true);

#[Group('integration')]
final class StockCountTest extends TestCase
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
        $this->database = 'flexcrm_test_'.strtolower($runId).'_f76_'.bin2hex(random_bytes(3));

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

    public function testCountVariancePreviewAndPostingDeltaMinusTwoIsIdempotent(): void
    {
        $repo = $this->repository(self::COMPANY_A);
        $commerz = new CommerzStockDocuments($repo);
        $previewAction = new PreviewStockVarianceAction($repo, $commerz);
        $stock = $this->bindFakeCommerz();

        $store = ['store_id' => UuidV7::generate()];
        $warehouse = UuidV7::generate();
        $item = UuidV7::generate();

        // Seed onHand = 7, reserved = 6 (so counted = 5 affects 1 reserved unit)
        $stock->seedLevel($item, $warehouse, onHand: 7, reserved: 6, version: 3);

        $doc = $repo->create($store, [
            'kind' => 'count',
            'warehouseId' => $warehouse,
            'documentAt' => '2026-12-21T10:00:00+00:00',
            'basisRef' => 'INV-COUNT-001',
            'lines' => [
                [
                    'variantId' => $item,
                    'quantity' => 5,
                    'expectedOnHand' => 7,
                    'unit' => 'pcs',
                ],
            ],
        ]);

        self::assertSame('count', $doc['kind']);
        self::assertSame('draft', $doc['state']);

        // Preview variance
        $preview = $previewAction->execute($doc['id'], ['expectedVersion' => 1]);
        self::assertStringStartsWith('rev:', $preview['inventoryRevision']);
        self::assertCount(1, $preview['discrepancies']);
        self::assertSame(7, $preview['discrepancies'][0]['expectedOnHand']);
        self::assertSame(5, $preview['discrepancies'][0]['counted']);
        self::assertSame(-2, $preview['discrepancies'][0]['delta']);
        self::assertSame(1, $preview['discrepancies'][0]['affectedReserved']);
        self::assertTrue($preview['discrepancies'][0]['hasMovement']);

        // Apply count: 7 -> 5 (delta -2)
        $first = $commerz->apply($doc, 'dispatch');
        self::assertCount(1, $first['refs']);
        self::assertSame(5, $stock->onHand($item, $warehouse));
        self::assertCount(1, $stock->movements);

        // Retry with same idempotency key does NOT change 5 (when called directly via Commerz idempotency)
        $stock->count(new CountStock(
            item: StockItemId::fromString($item),
            location: LocationId::fromString($warehouse),
            counted: 5,
            expectedOnHand: 7,
            reason: 'INV-COUNT-001',
            reference: 'crm-stock:'.$doc['id'].':1',
            idempotencyKey: \Commerz\Identity\IdempotencyKey::of('crm-stock:'.$doc['id'].':1'),
        ));
        self::assertSame(5, $stock->onHand($item, $warehouse));
        self::assertCount(1, $stock->movements);
    }

    public function testConcurrentMovementBetweenCountAndPostThrowsConflict(): void
    {
        $repo = $this->repository(self::COMPANY_A);
        $commerz = new CommerzStockDocuments($repo);
        $stock = $this->bindFakeCommerz();

        $store = ['store_id' => UuidV7::generate()];
        $warehouse = UuidV7::generate();
        $item = UuidV7::generate();

        $stock->seedLevel($item, $warehouse, onHand: 7, reserved: 0, version: 1);

        $doc = $repo->create($store, [
            'kind' => 'count',
            'warehouseId' => $warehouse,
            'documentAt' => '2026-12-21T10:00:00+00:00',
            'lines' => [
                ['variantId' => $item, 'quantity' => 5, 'expectedOnHand' => 7, 'unit' => 'pcs'],
            ],
        ]);

        // Concurrent writeoff of 1 between count and post -> onHand becomes 6
        $stock->adjust(new AdjustStock(
            item: StockItemId::fromString($item),
            location: LocationId::fromString($warehouse),
            delta: -1,
            reason: 'concurrent_shipment',
        ));
        self::assertSame(6, $stock->onHand($item, $warehouse));

        try {
            $commerz->apply($doc, 'dispatch');
            self::fail('Expected 409 stock_count_conflict');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
        }

        // Balance remains 6, no count movement was created
        self::assertSame(6, $stock->onHand($item, $warehouse));
    }

    public function testZeroVarianceCreatesNoMovementAndEmptyCountIsRejected(): void
    {
        $repo = $this->repository(self::COMPANY_A);
        $commerz = new CommerzStockDocuments($repo);
        $stock = $this->bindFakeCommerz();

        $store = ['store_id' => UuidV7::generate()];
        $warehouse = UuidV7::generate();
        $item = UuidV7::generate();
        $stock->seedLevel($item, $warehouse, onHand: 5, reserved: 0, version: 2);

        // Empty counted quantity is rejected (distinct from 0)
        try {
            $repo->create($store, [
                'kind' => 'count',
                'warehouseId' => $warehouse,
                'documentAt' => '2026-12-21T10:00:00+00:00',
                'lines' => [
                    ['variantId' => $item, 'quantity' => '', 'expectedOnHand' => 5, 'unit' => 'pcs'],
                ],
            ]);
            self::fail('Empty counted quantity must be rejected');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
        }

        // Zero counted quantity with expectedOnHand is accepted
        $zeroCountDoc = $repo->create($store, [
            'kind' => 'count',
            'warehouseId' => $warehouse,
            'documentAt' => '2026-12-21T10:00:00+00:00',
            'lines' => [
                ['variantId' => $item, 'quantity' => 0, 'expectedOnHand' => 5, 'unit' => 'pcs'],
            ],
        ]);
        self::assertSame(0, (int) $zeroCountDoc['lines'][0]['quantity_units']);

        // Zero variance: onHand = 5, counted = 5 -> no movement
        $noopDoc = $repo->create($store, [
            'kind' => 'count',
            'warehouseId' => $warehouse,
            'documentAt' => '2026-12-21T10:00:00+00:00',
            'lines' => [
                ['variantId' => $item, 'quantity' => 5, 'expectedOnHand' => 5, 'unit' => 'pcs'],
            ],
        ]);
        $result = $commerz->apply($noopDoc, 'dispatch');
        self::assertStringEndsWith(':noop', $result['refs'][1]);
        self::assertCount(0, $stock->movements);
        self::assertSame(5, $stock->onHand($item, $warehouse));
    }

    public function testWriteoffRequiresReasonChecksAvailableStockAndReverses(): void
    {
        $repo = $this->repository(self::COMPANY_A);
        $saveAction = new SaveStockDocumentAction($repo);
        $commerz = new CommerzStockDocuments($repo);
        $stock = $this->bindFakeCommerz();

        $store = ['store_id' => UuidV7::generate()];
        $warehouse = UuidV7::generate();
        $item = UuidV7::generate();
        $stock->seedLevel($item, $warehouse, onHand: 10, reserved: 7, version: 1); // available = 3

        // Missing reason -> 422
        try {
            $saveAction->execute($store, 'create', null, [
                'kind' => 'writeoff',
                'warehouseId' => $warehouse,
                'documentAt' => '2026-12-21T10:00:00+00:00',
                'lines' => [['variantId' => $item, 'quantity' => 2, 'unit' => 'pcs']],
            ]);
            self::fail('Writeoff without reason must fail');
        } catch (DomainProblem $e) {
            self::assertSame(422, $e->httpStatus());
        }

        // Writeoff exceeding available (4 > 3) -> 409 insufficient_stock
        $tooMuch = $saveAction->execute($store, 'create', null, [
            'kind' => 'writeoff',
            'warehouseId' => $warehouse,
            'documentAt' => '2026-12-21T10:00:00+00:00',
            'reason' => 'Damaged goods',
            'lines' => [['variantId' => $item, 'quantity' => 4, 'unit' => 'pcs']],
        ]);
        try {
            $commerz->apply($tooMuch, 'dispatch');
            self::fail('Writeoff exceeding available stock must fail');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
        }

        // Valid writeoff of 2
        $doc = $saveAction->execute($store, 'create', null, [
            'kind' => 'writeoff',
            'warehouseId' => $warehouse,
            'documentAt' => '2026-12-21T10:00:00+00:00',
            'reason' => 'Damaged goods',
            'lines' => [['variantId' => $item, 'quantity' => 2, 'unit' => 'pcs']],
        ]);
        $repo->markIntent($doc['id'], 'dispatch', UuidV7::generate());
        $applied = $commerz->apply($doc, 'dispatch');
        $repo->settle($doc['id'], 'dispatch', 'confirmed', $applied['refs']);
        self::assertSame(8, $stock->onHand($item, $warehouse));
        self::assertSame('posted', $repo->find($doc['id'])['state']);

        // Reverse writeoff restores 2 -> onHand = 10
        $reversed = $commerz->apply($repo->find($doc['id']), 'reverse');
        $repo->settle($doc['id'], 'reverse', 'confirmed', $reversed['refs']);
        self::assertSame(10, $stock->onHand($item, $warehouse));
        self::assertSame('reversed', $repo->find($doc['id'])['state']);
    }

    public function testCrossCompanyRlsBlocksReadingCountDocument(): void
    {
        $repoA = $this->repository(self::COMPANY_A);
        $store = ['store_id' => UuidV7::generate()];
        $doc = $repoA->create($store, [
            'kind' => 'count',
            'warehouseId' => UuidV7::generate(),
            'documentAt' => '2026-12-21T10:00:00+00:00',
            'lines' => [['variantId' => UuidV7::generate(), 'quantity' => 3, 'expectedOnHand' => 4, 'unit' => 'pcs']],
        ]);

        $this->setCompanyScope(self::COMPANY_B);
        $repoB = $this->repository(self::COMPANY_B);
        try {
            $repoB->find($doc['id']);
            self::fail('Company B must not read Company A stock count document');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
        }
    }

    private function repository(string $companyId): PostStockDocumentRepository
    {
        $connection = $this->connection;
        self::assertNotNull($connection);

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

        $port = new class($connection, $scope) implements ScopedDatabasePort
        {
            public function __construct(
                private readonly Connection $connection,
                private readonly ScopeContext $scope,
            ) {}

            public function run(callable $fn): mixed
            {
                return $fn();
            }

            public function isActive(): bool
            {
                return true;
            }

            public function connection(): Connection
            {
                return $this->connection;
            }

            public function scope(): ScopeContext
            {
                return $this->scope;
            }
        };

        return new PostStockDocumentRepository($port);
    }

    private function bindFakeCommerz(): object
    {
        $stock = new class implements StockLevels, Movements
        {
            /** @var array<string, array{onHand:int,reserved:int,version:int}> */
            public array $levels = [];
            /** @var array<string, bool> */
            public array $seenKeys = [];
            /** @var list<array<string, mixed>> */
            public array $movements = [];

            public function seedLevel(string $item, string $location, int $onHand, int $reserved = 0, int $version = 1): void
            {
                $this->levels[$item.'|'.$location] = ['onHand' => $onHand, 'reserved' => $reserved, 'version' => $version];
            }

            public function onHand(string $item, string $location): int
            {
                return $this->levels[$item.'|'.$location]['onHand'] ?? 0;
            }

            private function view(StockItemId $item, LocationId $location): StockLevelView
            {
                $k = $item->value.'|'.$location->value;
                $row = $this->levels[$k] ?? ['onHand' => 0, 'reserved' => 0, 'version' => 1];

                return new StockLevelView(
                    item: $item,
                    sku: 'SKU',
                    location: $location,
                    locationCode: 'LOC',
                    onHand: $row['onHand'],
                    reserved: $row['reserved'],
                    safetyStock: 0,
                    version: $row['version'],
                    updatedAt: new DateTimeImmutable,
                );
            }

            public function receive(ReceiveStock $command): StockLevelView
            {
                $key = $command->idempotencyKey?->value;
                if ($key === null || ! isset($this->seenKeys[$key])) {
                    if ($key !== null) {
                        $this->seenKeys[$key] = true;
                    }
                    $k = $command->item->value.'|'.$command->location->value;
                    $cur = $this->levels[$k] ?? ['onHand' => 0, 'reserved' => 0, 'version' => 1];
                    $cur['onHand'] += $command->quantity;
                    $cur['version']++;
                    $this->levels[$k] = $cur;
                    $this->movements[] = ['kind' => 'receive', 'delta' => $command->quantity, 'ref' => $command->reference];
                }

                return $this->view($command->item, $command->location);
            }

            public function adjust(AdjustStock $command): StockLevelView
            {
                $key = $command->idempotencyKey?->value;
                if ($key === null || ! isset($this->seenKeys[$key])) {
                    if ($key !== null) {
                        $this->seenKeys[$key] = true;
                    }
                    $k = $command->item->value.'|'.$command->location->value;
                    $cur = $this->levels[$k] ?? ['onHand' => 0, 'reserved' => 0, 'version' => 1];
                    $cur['onHand'] += $command->delta;
                    $cur['version']++;
                    $this->levels[$k] = $cur;
                    $this->movements[] = ['kind' => 'adjust', 'delta' => $command->delta, 'ref' => $command->reference];
                }

                return $this->view($command->item, $command->location);
            }

            public function count(CountStock $command): StockLevelView
            {
                $key = $command->idempotencyKey?->value;
                if ($key === null || ! isset($this->seenKeys[$key])) {
                    if ($key !== null) {
                        $this->seenKeys[$key] = true;
                    }
                    $k = $command->item->value.'|'.$command->location->value;
                    $cur = $this->levels[$k] ?? ['onHand' => 0, 'reserved' => 0, 'version' => 1];
                    $delta = $command->counted - $cur['onHand'];
                    $cur['onHand'] = $command->counted;
                    $cur['version']++;
                    $this->levels[$k] = $cur;
                    $this->movements[] = ['kind' => 'count', 'delta' => $delta, 'ref' => $command->reference];
                }

                return $this->view($command->item, $command->location);
            }

            public function setSafetyStock(SetSafetyStock $command): StockLevelView
            {
                return $this->view($command->item, $command->location);
            }

            public function level(StockItemId $item, LocationId $location): StockLevelView
            {
                return $this->view($item, $location);
            }

            public function list(ListStockLevels|ListMovements $query): Page
            {
                if ($query instanceof ListMovements) {
                    $items = [
                        new MovementView(
                            id: 1,
                            item: StockItemId::fromString(UuidV7::generate()),
                            sku: 'SKU',
                            location: LocationId::fromString(UuidV7::generate()),
                            locationCode: 'LOC',
                            kind: MovementKind::CountAdjustment,
                            delta: -2,
                            balanceAfter: 5,
                            reason: 'count',
                            reference: $query->reference,
                            actor: null,
                            occurredAt: new DateTimeImmutable,
                        ),
                    ];

                    return new Page($items, null);
                }

                return new Page([], null);
            }
        };

        $container = Container::getInstance();
        $container->instance(StockLevels::class, $stock);
        $container->instance(Movements::class, $stock);

        return $stock;
    }

    private function setCompanyScope(string $companyId): void
    {
        self::assertNotNull($this->runtimePdo);
        $stmt = $this->runtimePdo->prepare("SELECT set_config('flexcrm.company_id', ?, false), set_config('flexcrm.visible_company_ids', ?, false)");
        $stmt->execute([$companyId, '{'.$companyId.'}']);
    }

    private function extractMigrationSql(): string
    {
        $path = dirname(__DIR__, 3).'/database/migrations/2026_12_18_001072_expand_stock_documents.php';
        $content = file_get_contents($path);
        self::assertIsString($content);
        if (preg_match("/<<<'SQL'\n(.+?)\nSQL/s", $content, $m) !== 1) {
            self::fail('Could not extract migration SQL from '.$path);
        }

        return $m[1];
    }

    private function connectPdo(string $db): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $this->env('TEST_PGHOST', 'flexcrm-crmfunc-pg19'),
            $this->env('TEST_PGPORT', '5432'),
            $db,
        );

        return new PDO($dsn, $this->env('TEST_PGUSER', 'postgres'), $this->env('TEST_PGPASSWORD', 'postgres'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    private function env(string $key, string $default): string
    {
        $value = getenv($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
