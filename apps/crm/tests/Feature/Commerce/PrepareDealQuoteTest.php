<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Commerce\Application\Actions\ConvertQuoteToOrderHandler;
use FlexCrm\Modules\Commerce\Application\Actions\PrepareDealQuoteAction;
use FlexCrm\Modules\Commerce\Application\Actions\SyncQuoteToDealHandler;
use FlexCrm\Modules\Commerce\Application\Dtos\PrepareDealQuoteInput;
use FlexCrm\Modules\Commerce\Application\Services\B2bQuoteWorkflowHandler;
use FlexCrm\Modules\Commerce\Contracts\CommerceGateway;
use FlexCrm\Modules\Commerce\Contracts\FxSnapshotStore;
use FlexCrm\Modules\Commerce\Contracts\QuoteDealSync;
use FlexCrm\Modules\Commerce\Domain\FxSnapshotPolicy;
use FlexCrm\Modules\Commerce\Domain\StoreScopeGuard;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PrepareDealQuoteRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

if (is_file(dirname(__DIR__, 3).'/vendor/autoload.php')) {
    $loader = require dirname(__DIR__, 3).'/vendor/autoload.php';
} elseif (is_file('/opt/flexcrm/apps/crm/vendor/autoload.php')) {
    $loader = require '/opt/flexcrm/apps/crm/vendor/autoload.php';
}
if (isset($loader) && is_object($loader) && method_exists($loader, 'setPsr4')) {
    $loader->setPsr4('FlexCrm\\Modules\\Commerce\\', dirname(__DIR__, 5).'/modules/crm/Commerce/src/');
}

#[Group('integration')]
final class PrepareDealQuoteTest extends TestCase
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
        $this->database = 'flexcrm_test_'.strtolower($runId).'_f71_'.bin2hex(random_bytes(3));

        $this->adminPdo = $this->connectPdo($this->env('TEST_PGMAINTENANCE_DB', 'postgres'));
        $this->adminPdo->exec('CREATE DATABASE '.$this->database.' TEMPLATE template_flexcrm_v1');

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

    public function testPrepareDealQuoteValidatesDealVersionAndRejectsFractionalQuantity(): void
    {
        $dealId = $this->seedOpenDeal(self::COMPANY_A, version: 4, currency: 'RUB');
        $store = $this->storeContext(self::COMPANY_A);
        $variantId = UuidV7::generate();
        $businessUnitId = UuidV7::generate();
        $buyerId = UuidV7::generate();

        // 1. Fractional quantity must be rejected with 422 before hitting the database.
        try {
            PrepareDealQuoteInput::fromArray([
                'deal_id' => $dealId,
                'deal_version' => 4,
                'business_unit_id' => $businessUnitId,
                'buyer_id' => $buyerId,
                'currency' => 'RUB',
                'lines' => [
                    ['line_id' => '1', 'variant_id' => $variantId, 'quantity' => 1.5],
                ],
            ]);
            self::fail('Expected 422 DomainProblem for fractional quantity.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        $gateway = new InMemoryCommerceGateway();
        $dealsSync = new InMemoryQuoteDealSync($dealId, 'open', 'RUB');
        $repo = new PrepareDealQuoteRepository($this->scopedDb(self::COMPANY_A));
        $workflow = new B2bQuoteWorkflowHandler($gateway, new StoreScopeGuard($gateway), $dealsSync);
        $action = new PrepareDealQuoteAction($repo, $workflow);

        // 2. Stale deal_version must be rejected with 409.
        $this->runtimePdo->beginTransaction();
        try {
            $action->execute($store, PrepareDealQuoteInput::fromArray([
                'deal_id' => $dealId,
                'deal_version' => 5,
                'business_unit_id' => $businessUnitId,
                'buyer_id' => $buyerId,
                'currency' => 'RUB',
                'lines' => [
                    ['line_id' => '1', 'variant_id' => $variantId, 'quantity' => 2],
                ],
            ]));
            self::fail('Expected 409 DomainProblem for stale deal_version.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
        } finally {
            $this->runtimePdo->rollBack();
        }

        // 3. Matching deal_version and integer quantity succeeds.
        $this->runtimePdo->beginTransaction();
        $quote = $action->execute($store, PrepareDealQuoteInput::fromArray([
            'deal_id' => $dealId,
            'deal_version' => 4,
            'business_unit_id' => $businessUnitId,
            'buyer_id' => $buyerId,
            'currency' => 'RUB',
            'lines' => [
                ['line_id' => '1', 'variant_id' => $variantId, 'quantity' => 2],
            ],
        ]));
        $this->runtimePdo->commit();

        self::assertSame($dealId, $quote['deal_id']);
        self::assertSame(4, $quote['deal_version']);
        self::assertSame($quote['id'], $quote['revision_token']);
        self::assertSame('quote_request', $quote['kind']);
        self::assertSame($dealId, $gateway->linkedDeal($store, 'quote_request', $quote['id']));
    }

    public function testQuoteStageChecksIfMatchAndApprovedAmountIsImmutable(): void
    {
        $dealId = $this->seedOpenDeal(self::COMPANY_A, version: 1, currency: 'RUB');
        $store = $this->storeContext(self::COMPANY_A);
        $gateway = new InMemoryCommerceGateway();
        $dealsSync = new InMemoryQuoteDealSync($dealId, 'open', 'RUB');
        $workflow = new B2bQuoteWorkflowHandler($gateway, new StoreScopeGuard($gateway), $dealsSync);

        $request = $workflow->execute($store, 'request', null, [
            'deal_id' => $dealId,
            'business_unit_id' => UuidV7::generate(),
            'buyer_id' => UuidV7::generate(),
            'currency' => 'RUB',
            'lines' => [
                ['line_id' => '1', 'variant_id' => UuidV7::generate(), 'quantity' => 2, 'unit_price_minor' => 10000],
            ],
        ]);

        // Wrong If-Match token on stage must return 412.
        try {
            $workflow->execute($store, 'stage', $request['id'], ['note' => 'v1'], '"'.UuidV7::generate().'"');
            self::fail('Expected 412 DomainProblem for mismatched If-Match.');
        } catch (DomainProblem $problem) {
            self::assertSame(412, $problem->httpStatus());
        }

        $staged = $workflow->execute($store, 'stage', $request['id'], [
            'valid_until' => '2030-01-01T00:00:00+00:00',
            'note' => 'Approved terms',
        ], '"'.$request['id'].'"');
        $approved = $workflow->execute($store, 'approve', $staged['id'], []);

        // Price list mutation afterwards must not alter the approved quote's locked total_minor.
        $gateway->currentPriceMinor = 99999;
        $fetched = $workflow->execute($store, 'show', $approved['id'], []);

        self::assertSame('negotiated_quote', $fetched['kind']);
        self::assertSame(20000, $fetched['total_minor']);
        self::assertSame('RUB', $fetched['currency']);
        self::assertSame($approved['id'], $fetched['revision_token']);
    }

    public function testExpiredQuoteCannotBeConverted(): void
    {
        $dealId = $this->seedOpenDeal(self::COMPANY_A, version: 1, currency: 'RUB');
        $store = $this->storeContext(self::COMPANY_A);
        $gateway = new InMemoryCommerceGateway();
        $dealsSync = new InMemoryQuoteDealSync($dealId, 'open', 'RUB');
        $fxStore = new InMemoryFxSnapshotStore();

        $quoteId = UuidV7::generate();
        $gateway->seedNegotiatedQuote($store, $quoteId, $dealId, totalMinor: 20000, currency: 'RUB', validUntil: '2020-01-01T00:00:00+00:00');

        $converter = new ConvertQuoteToOrderHandler(
            $gateway,
            new StoreScopeGuard($gateway),
            $dealsSync,
            $fxStore,
            new FxSnapshotPolicy(),
            new SyncQuoteToDealHandler($dealsSync),
        );

        try {
            $converter->execute($store, $quoteId, '"'.$quoteId.'"');
            self::fail('Expected 409 quote_expired DomainProblem.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('commerce.quote_expired', $problem->errorCode);
        }
    }

    public function testConvertQuoteToOrderIsIdempotentAndChecksIfMatch(): void
    {
        $dealId = $this->seedOpenDeal(self::COMPANY_A, version: 1, currency: 'RUB');
        $store = $this->storeContext(self::COMPANY_A);
        $gateway = new InMemoryCommerceGateway();
        $dealsSync = new InMemoryQuoteDealSync($dealId, 'open', 'RUB');
        $fxStore = new InMemoryFxSnapshotStore();

        $quoteId = UuidV7::generate();
        $gateway->seedNegotiatedQuote($store, $quoteId, $dealId, totalMinor: 25000, currency: 'RUB', validUntil: '2030-01-01T00:00:00+00:00');

        $converter = new ConvertQuoteToOrderHandler(
            $gateway,
            new StoreScopeGuard($gateway),
            $dealsSync,
            $fxStore,
            new FxSnapshotPolicy(),
            new SyncQuoteToDealHandler($dealsSync),
        );

        // Wrong If-Match token must return 412.
        try {
            $converter->execute($store, $quoteId, '"'.UuidV7::generate().'"');
            self::fail('Expected 412 precondition_failed DomainProblem.');
        } catch (DomainProblem $problem) {
            self::assertSame(412, $problem->httpStatus());
        }

        // First conversion creates order and syncs snapshot to deal.
        $order1 = $converter->execute($store, $quoteId, '"'.$quoteId.'"');
        // Second conversion (retry after lost response) returns the exact same order without creating a second one.
        $order2 = $converter->execute($store, $quoteId, '"'.$quoteId.'"');

        self::assertSame($order1['id'], $order2['id']);
        self::assertSame(1, $gateway->ordersCreated);
        self::assertSame(25000, $order1['total_minor']);
        self::assertSame('RUB', $order1['currency']);
        self::assertSame($order1['id'], $dealsSync->linkedOrderId);
        self::assertSame($quoteId, $dealsSync->syncedQuoteId);
    }

    public function testCompanyIsolationBlocksCrossTenantDealQuote(): void
    {
        $dealId = $this->seedOpenDeal(self::COMPANY_A, version: 1, currency: 'RUB');

        $this->setCompanyScope(self::COMPANY_B);
        $repoB = new PrepareDealQuoteRepository($this->scopedDb(self::COMPANY_B));

        $this->runtimePdo->beginTransaction();
        try {
            $repoB->requireOpenDeal($this->storeContext(self::COMPANY_B), $dealId, 1);
            self::fail('Expected 404 missing DomainProblem across tenant boundary.');
        } catch (DomainProblem $problem) {
            self::assertSame(404, $problem->httpStatus());
        } finally {
            $this->runtimePdo->rollBack();
        }
    }

    private function seedOpenDeal(string $companyId, int $version, string $currency): string
    {
        $pipelineId = UuidV7::generate();
        $stageId = UuidV7::generate();
        $dealId = UuidV7::generate();

        $this->connection->table('crm.crm_pipelines')->insert([
            'id' => $pipelineId,
            'company_id' => $companyId,
            'entity_type' => 'deal',
            'code' => 'sales-'.substr($pipelineId, 0, 8),
            'name' => 'Sales',
            'is_default' => true,
            'created_at' => '2026-12-20T00:00:00+00:00',
            'updated_at' => '2026-12-20T00:00:00+00:00',
        ]);

        $this->connection->table('crm.crm_stages')->insert([
            'id' => $stageId,
            'company_id' => $companyId,
            'pipeline_id' => $pipelineId,
            'code' => 'new',
            'name' => 'New',
            'semantics' => 'open',
            'sort_order' => 1,
            'win_probability' => 10,
            'default_forecast_category' => 'pipeline',
            'created_at' => '2026-12-20T00:00:00+00:00',
            'updated_at' => '2026-12-20T00:00:00+00:00',
        ]);

        $this->connection->table('crm.crm_deals')->insert([
            'id' => $dealId,
            'company_id' => $companyId,
            'pipeline_id' => $pipelineId,
            'stage_id' => $stageId,
            'owner_id' => '0194f3a0-0002-7000-8000-000000000002',
            'title' => 'F7.1 Test Deal',
            'status' => 'open',
            'currency' => $currency,
            'base_currency' => $currency,
            'version' => $version,
            'created_at' => '2026-12-20T00:00:00+00:00',
            'updated_at' => '2026-12-20T00:00:00+00:00',
        ]);

        return $dealId;
    }

    private function storeContext(string $companyId): array
    {
        return [
            'company_id' => $companyId,
            'store_id' => '00000000-0000-4000-8000-000000000001',
            'channel_id' => '00000000-0000-4000-8000-000000000002',
            'default_currency' => 'RUB',
            'default_locale' => 'ru-RU',
            'actor_id' => '0194f3a0-0002-7000-8000-000000000002',
        ];
    }

    private function scopedDb(string $companyId): ScopedDatabasePort
    {
        $conn = $this->connection;

        return new class($conn, $companyId) implements ScopedDatabasePort
        {
            public function __construct(
                private readonly Connection $conn,
                private readonly string $companyId,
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
                return $this->conn;
            }

            public function scope(): ScopeContext
            {
                return new ScopeContext(
                    mode: ScopeMode::Tenant,
                    accountId: '0194f3a0-0000-7000-8000-000000000000',
                    companyId: $this->companyId,
                    companyScopeIds: [$this->companyId],
                    actorId: '0194f3a0-0002-7000-8000-000000000002',
                    activeRoleId: null,
                    searchPath: SchemaSearchPath::from(['commerce', 'crm', 'sales', 'public']),
                );
            }
        };
    }

    private function setCompanyScope(string $companyId): void
    {
        $this->runtimePdo->exec("SELECT set_config('flexcrm.account_id', '0194f3a0-0000-7000-8000-000000000000', false)");
        $this->runtimePdo->exec("SELECT set_config('flexcrm.company_id', '{$companyId}', false)");
        $this->runtimePdo->exec("SELECT set_config('flexcrm.visible_company_ids', '{{$companyId}}', false)");
    }

    private function connectPdo(string $db): PDO
    {
        $host = $this->env('TEST_PGHOST', 'flexcrm-crmfunc-pg19');
        $port = $this->env('TEST_PGPORT', '5432');
        $user = $this->env('TEST_PGUSER', 'postgres');
        $pass = $this->env('TEST_PGPASSWORD', 'postgres');

        return new PDO("pgsql:host={$host};port={$port};dbname={$db}", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    private function env(string $key, string $default): string
    {
        $value = getenv($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}

final class InMemoryCommerceGateway implements CommerceGateway
{
    public int $currentPriceMinor = 10000;
    public int $ordersCreated = 0;

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $records = [];

    /** @var array<string, string> */
    private array $dealLinks = [];

    public function seedNegotiatedQuote(array $store, string $quoteId, string $dealId, int $totalMinor, string $currency, ?string $validUntil): void
    {
        $this->records['negotiated_quote'][$quoteId] = [
            'id' => $quoteId,
            'kind' => 'negotiated_quote',
            'status' => 'published',
            'currency' => $currency,
            'total_minor' => $totalMinor,
            'valid_until' => $validUntil,
            'revision' => 1,
            'locked_lines' => '[]',
        ];
        $this->dealLinks['negotiated_quote:'.$quoteId] = $dealId;
    }

    public function findStore(string $companyId, string $storeId, string $channelId): ?array
    {
        return ['company_id' => $companyId, 'store_id' => $storeId, 'channel_id' => $channelId];
    }

    public function listRecords(array $store, string $kind, ?string $after = null): array
    {
        return array_values($this->records[$kind] ?? []);
    }

    public function findRecord(array $store, string $kind, string $id, bool $lock = false): ?array
    {
        return $this->records[$kind][$id] ?? null;
    }

    public function writeCatalog(array $store, string $kind, string $operation, ?string $id, array $input): array
    {
        return [];
    }

    public function changeQuote(array $store, string $operation, ?array $quote, array $input): array
    {
        if ($operation === 'request') {
            $id = UuidV7::generate();
            $total = 0;
            foreach ($input['lines'] as $line) {
                $unit = (int) ($line['unit_price_minor'] ?? $this->currentPriceMinor);
                $total += $unit * (int) $line['quantity'];
            }
            $record = [
                'id' => $id,
                'kind' => 'quote_request',
                'status' => 'submitted',
                'currency' => $input['currency'] ?? $store['default_currency'],
                'total_minor' => $total,
                'valid_until' => null,
            ];
            $this->records['quote_request'][$id] = $record;

            return $record;
        }
        if ($operation === 'stage') {
            $id = UuidV7::generate();
            $record = [
                'id' => $id,
                'kind' => 'staged_quote',
                'status' => 'staged',
                'currency' => $quote['currency'],
                'total_minor' => $quote['total_minor'],
                'valid_until' => $input['valid_until'] ?? null,
            ];
            $this->records['staged_quote'][$id] = $record;

            return $record;
        }
        if ($operation === 'approve') {
            $id = UuidV7::generate();
            $record = [
                'id' => $id,
                'kind' => 'negotiated_quote',
                'status' => 'published',
                'currency' => $quote['currency'],
                'total_minor' => $quote['total_minor'],
                'valid_until' => $quote['valid_until'] ?? null,
                'revision' => 1,
                'locked_lines' => '[]',
            ];
            $this->records['negotiated_quote'][$id] = $record;

            return $record;
        }
        if ($operation === 'convert') {
            $orderId = UuidV7::generate();
            $this->ordersCreated++;
            $order = [
                'id' => $orderId,
                'kind' => 'orders',
                'currency' => $quote['currency'],
                'total_minor' => $quote['total_minor'],
                'state' => 'placed',
            ];
            $this->records['orders'][$orderId] = $order;
            $this->records['negotiated_quote'][$quote['id']]['status'] = 'converted';
            $this->records['negotiated_quote'][$quote['id']]['converted_order_ref'] = 'order:'.$orderId;

            return $order;
        }

        return $quote ?? [];
    }

    public function changeOrder(array $store, string $operation, array $order, array $input): array
    {
        return $order;
    }

    public function linkedDeal(array $store, string $kind, string $id): ?string
    {
        return $this->dealLinks[$kind.':'.$id] ?? null;
    }

    public function linkQuote(array $store, string $kind, string $id, string $dealId, bool $primary = false): void
    {
        $this->dealLinks[$kind.':'.$id] = $dealId;
    }

    public function lockConversion(array $store, string $quoteId): void {}

    public function publish(string $event, string $aggregateType, string $aggregateId, int $version, array $payload): void {}
}

final class InMemoryQuoteDealSync implements QuoteDealSync
{
    public ?string $syncedQuoteId = null;
    public ?string $linkedOrderId = null;

    public function __construct(
        private readonly string $dealId,
        private readonly string $status,
        private readonly string $currency,
    ) {}

    public function sync(array $store, string $dealId, array $quote): void
    {
        $this->syncedQuoteId = $quote['id'];
    }

    public function linkOrder(array $store, string $dealId, string $quoteId, string $orderId): void
    {
        $this->linkedOrderId = $orderId;
    }

    public function fxTerms(array $store, string $dealId): array
    {
        return [
            'id' => $this->dealId,
            'status' => $this->status,
            'currency' => $this->currency,
            'base_currency' => $this->currency,
            'fx_rate' => '1.00000000',
            'fx_source' => 'identity',
            'fx_rate_date' => '2026-12-20',
            'commerz_order_id' => $this->linkedOrderId,
        ];
    }
}

final class InMemoryFxSnapshotStore implements FxSnapshotStore
{
    /** @var array<string, array<string, mixed>> */
    private array $snapshots = [];

    public function find(array $store, string $orderId): ?array
    {
        return $this->snapshots[$orderId] ?? null;
    }

    public function finalize(array $store, array $order, string $quoteId, array $fx): void
    {
        $this->snapshots[$order['id']] = ['quote_id' => $quoteId, 'fx' => $fx];
    }
}
