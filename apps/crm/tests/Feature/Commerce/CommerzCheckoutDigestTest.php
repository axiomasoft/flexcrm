<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Commerce;

use App\Operations\CrmOperationIntentDispatcher;
use App\Operations\CrmOperationIntentHandler;
use Commerz\Context\CommerceContext;
use Commerz\Errors\IdempotencyConflict;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Inventory\Items\Contracts\StockItems;
use Commerz\Inventory\Items\Data\CreateStockItem;
use Commerz\Inventory\Items\Data\LinkSellable;
use Commerz\Inventory\Locations\Contracts\Locations;
use Commerz\Inventory\Locations\Data\CreateLocation;
use Commerz\Inventory\Sources\Contracts\StockSources;
use Commerz\Inventory\Sources\Data\AssignSource;
use Commerz\Inventory\Stock\Contracts\StockLevels;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Operations\Fingerprint;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Pricing\PriceLists\Data\PriceListId;
use Commerz\Pricing\Prices\Contracts\Prices;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\AcceptedQuoteDigest;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Exceptions\QuoteCompositionChanged;
use Commerz\Sales\Orders\Contracts\Orders;
use Commerz\Sales\Orders\Data\OrderView;
use Commerz\Sales\Orders\Exceptions\OrderNotFound;
use Commerz\Schema\CommerzSchemaSets;
use Commerz\Shipping\Methods\Contracts\Methods;
use Commerz\Shipping\Methods\Data\CreateMethod;
use Commerz\Shipping\Methods\Data\MethodId;
use Commerz\Shipping\Methods\Data\SetMethodRates;
use Commerz\Shipping\Methods\Data\ZoneRate;
use Commerz\Shipping\Rates\Data\RateSpec;
use Commerz\Shipping\Zones\Contracts\Zones;
use Commerz\Shipping\Zones\Data\CreateZone;
use Commerz\Shipping\Zones\Data\ZoneId;
use Commerz\Shipping\Zones\Data\ZoneMember;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\StoreId;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\Commerce\Application\Actions\ManageCatalogHandler;
use FlexCrm\Modules\Commerce\Domain\StoreScopeGuard;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexCrm\Tests\CrmCore\Tenancy\RuntimeTestCase;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Verification\BindingExpectation;

require_once dirname(__DIR__).'/Tenancy/SafeTenantRuntimeL1L2Test.php';

#[Group('integration')]
final class CommerzCheckoutDigestTest extends RuntimeTestCase
{
    private const string COMPANY_A = self::COMPANY;
    private const string COMPANY_B = '0194f3a0-0007-7000-8000-000000000008';

    private GuardedPostgresProvisioner $provisioner;
    private string $database;
    private PDO $admin;
    private string $storeA;
    private string $channelA;
    private string $storeB;
    private string $channelB;

    protected function setUp(): void
    {
        parent::setUp();
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $this->provisioner = new GuardedPostgresProvisioner(
            $guard,
            $this->admin(self::liveValue('TEST_PGMAINTENANCE_DB'))->catalog(),
            new TestRunJournal($guard),
        );
        $this->database = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$guard->runId();
        $this->provisioner->create($this->database, 'flexcrm_test_'.$guard->runId().'_tpl_v1');
        $this->admin = $this->admin($this->database)->catalog()->pdo();

        $stamp = $this->admin->prepare('UPDATE public.tenant_binding SET resource_ref=?,incarnation=?,recovery_generation=? WHERE singleton');
        $stamp->execute(['account:'.self::ACCOUNT, self::INCARNATION, self::GENERATION]);
        self::assertSame(1, $stamp->rowCount());

        $this->admin->prepare("INSERT INTO org.org_users(id,email,full_name,is_company_owner) VALUES (?,'test@example.invalid','Fixture',true)")
            ->execute([self::ACTOR]);

        $root = 'c_'.str_replace('-', '', self::COMPANY_A);
        $labelB = 'c_'.str_replace('-', '', self::COMPANY_B);
        $paths = [
            self::COMPANY_A => $root,
            self::COMPANY_B => $root.'.'.$labelB,
        ];

        foreach ([self::COMPANY_A, self::COMPANY_B] as $company) {
            $label = 'c_'.str_replace('-', '', $company);
            $primary = $company === self::COMPANY_A;
            $this->admin->prepare(<<<'SQL'
                INSERT INTO org.org_companies(id,parent_company_id,label,kind,name,is_holding_root,is_primary,path)
                VALUES (?,?,?,?,'Fixture',?,?,?::ext.ltree)
                SQL)->execute([
                    $company,
                    $primary ? null : self::COMPANY_A,
                    $label,
                    $primary ? 'holding_root' : 'legal_entity',
                    (int) $primary,
                    (int) $primary,
                    $paths[$company],
                ]);
            $this->admin->prepare('INSERT INTO org.org_company_members(company_id,user_id) VALUES (?,?)')
                ->execute([$company, self::ACTOR]);
        }

        $this->storeA = UuidV7::generate();
        $this->channelA = UuidV7::generate();
        $this->storeB = UuidV7::generate();
        $this->channelB = UuidV7::generate();

        foreach ([
            [self::COMPANY_A, $this->storeA, $this->channelA, $paths[self::COMPANY_A], 'A-'],
            [self::COMPANY_B, $this->storeB, $this->channelB, $paths[self::COMPANY_B], 'B-'],
        ] as [$company, $storeId, $channelId, $orgPath, $prefix]) {
            $this->admin->prepare(<<<'SQL'
                INSERT INTO commerce.cmz_stores (id, code, name, default_currency, order_number_prefix, status, created_at, updated_at)
                VALUES (?, ?, ?, 'RUB', ?, 'active', pg_catalog.statement_timestamp(), pg_catalog.statement_timestamp())
                SQL)->execute([$storeId, $storeId, 'Store '.$prefix, $prefix]);

            $this->admin->prepare(<<<'SQL'
                INSERT INTO commerce.cmz_channels
                    (id, store_id, code, name, currencies, default_currency, locales, default_locale, prices_include_tax, status, created_at, updated_at)
                VALUES
                    (?, ?, ?, ?, '["RUB"]'::jsonb, 'RUB', '["en"]'::jsonb, 'en', false, 'active', pg_catalog.statement_timestamp(), pg_catalog.statement_timestamp())
                SQL)->execute([$channelId, $storeId, $channelId, 'Channel '.$prefix]);

            $this->admin->prepare(<<<'SQL'
                INSERT INTO commerce.tcom_company_stores (company_id, store_id, channel_id, default_currency, is_active, org_path)
                VALUES (?, ?, ?, 'RUB', true, ?::ext.ltree)
                SQL)->execute([$company, $storeId, $channelId, $orgPath]);
        }
    }

    protected function tearDown(): void
    {
        unset($this->admin);
        $this->provisioner->drop($this->database, $this->database);
        parent::tearDown();
    }

    public function test_legacy_place_order_without_digest_and_catalog_s21_invariants_in_crm(): void
    {
        $app = $this->runtime('crm_core_runtime');
        self::assertFalse($app['config']->get('packman.schema.auto_load_migrations'));
        $schemaPaths = CommerzSchemaSets::migrationPaths($app);
        self::assertCount(10, $schemaPaths);
        $resolvedSchemaPaths = array_map(realpath(...), $schemaPaths);
        foreach ($app->make('migrator')->paths() as $path) {
            self::assertStringNotContainsString('/vendor/', $path);
            self::assertStringNotContainsString('/.private-vendor/', $path);
            self::assertNotContains(realpath($path), $resolvedSchemaPaths);
        }

        $inventory = $this->admin->query(<<<'SQL'
            SELECT count(DISTINCT c.oid)::int AS tables, count(a.attname)::int AS tenant_columns
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            LEFT JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id' AND NOT a.attisdropped
            WHERE n.nspname = 'commerce' AND c.relkind IN ('r', 'p') AND left(c.relname, 4) = 'cmz_'
            SQL)->fetch(PDO::FETCH_ASSOC);
        self::assertSame(113, $inventory['tables']);
        self::assertSame(0, $inventory['tenant_columns']);
        self::assertTrue($this->admin->query("SELECT pg_catalog.to_regclass('commerce.cmz_cart_placements') IS NULL")->fetchColumn());

        $fixture = $this->seedCompanyStoreFixture(self::COMPANY_A, $this->storeA, $this->channelA, 'legacy');
        $cartId = $this->createDeliverableCart(self::COMPANY_A, $this->storeA, $this->channelA, $fixture['sellable'], $fixture['method_code']);

        $accepted = $this->inCompanyStore(self::COMPANY_A, $this->storeA, $this->channelA,
            static fn (Application $runtime): object => $runtime->make(Carts::class)->quote($cartId));
        self::assertSame(9000, $accepted->lines[0]->subtotal->amountMinor);
        self::assertSame(1000, $accepted->delivery?->price->amountMinor);
        self::assertSame(10000, $accepted->total->amountMinor);

        $legacyKey = IdempotencyKey::of('legacy-checkout-a');
        $legacyCommand = new PlaceOrder($cartId, $accepted->total, $legacyKey);
        self::assertNull($legacyCommand->expectedQuoteDigest);
        self::assertNull($legacyCommand->actor);

        $this->shiftCompositionSameTotal(
            self::COMPANY_A,
            $this->storeA,
            $this->channelA,
            $fixture['price_list_id'],
            $fixture['sellable'],
            $fixture['zone_id'],
            $fixture['method_id'],
        );

        $cartVersion = $this->inCompanyStore(self::COMPANY_A, $this->storeA, $this->channelA,
            static fn (Application $runtime): int => $runtime->make(Carts::class)->find($cartId)->version);

        $order = $this->placeOrder(self::COMPANY_A, $this->storeA, $this->channelA, $legacyCommand);
        self::assertSame(10000, $order->total->amountMinor);
        self::assertSame(8500, $order->lines[0]->subtotal->amountMinor);
        self::assertSame(1500, $order->delivery?->price->amountMinor);

        $replayed = $this->placeOrder(self::COMPANY_A, $this->storeA, $this->channelA, $legacyCommand);
        self::assertSame($order->id->value, $replayed->id->value);

        self::assertSame(1, $this->countOrdersForChannel($this->channelA));
        self::assertSame(1, $this->countReservationsForChannel($this->channelA));
        self::assertSame(1, $this->countReceiptsForKey($legacyKey->value));

        $fingerprintStmt = $this->admin->prepare("SELECT fingerprint FROM commerce.cmz_operation_receipts WHERE scope = 'sales.place_order' AND key = ?");
        $fingerprintStmt->execute([$legacyKey->value]);
        self::assertSame(Fingerprint::of([
            'cart' => $cartId->value,
            'version' => $cartVersion,
            'expected_total' => [10000, 'RUB'],
        ]), $fingerprintStmt->fetchColumn());
    }

    public function test_two_companies_enforce_accepted_quote_digest_and_idempotent_replay(): void
    {
        /** @var array<string, OrderView> $placedOrders */
        $placedOrders = [];

        foreach ([
            [self::COMPANY_A, $this->storeA, $this->channelA, 'co-a'],
            [self::COMPANY_B, $this->storeB, $this->channelB, 'co-b'],
        ] as [$company, $storeId, $channelId, $tag]) {
            $fixture = $this->seedCompanyStoreFixture($company, $storeId, $channelId, $tag);
            $cartId = $this->createDeliverableCart($company, $storeId, $channelId, $fixture['sellable'], $fixture['method_code']);

            $accepted = $this->inCompanyStore($company, $storeId, $channelId,
                static fn (Application $runtime): object => $runtime->make(Carts::class)->quote($cartId));
            self::assertSame(9000, $accepted->lines[0]->subtotal->amountMinor);
            self::assertSame(1000, $accepted->delivery?->price->amountMinor);
            self::assertSame(10000, $accepted->total->amountMinor);

            $staleDigest = AcceptedQuoteDigest::fromQuote($accepted);
            self::assertMatchesRegularExpression('/\Av1:[0-9a-f]{64}\z/', $staleDigest->value());

            $this->shiftCompositionSameTotal(
                $company,
                $storeId,
                $channelId,
                $fixture['price_list_id'],
                $fixture['sellable'],
                $fixture['zone_id'],
                $fixture['method_id'],
            );

            $current = $this->inCompanyStore($company, $storeId, $channelId,
                static fn (Application $runtime): object => $runtime->make(Carts::class)->quote($cartId));
            self::assertTrue($current->total->equals($accepted->total));
            self::assertSame(8500, $current->lines[0]->subtotal->amountMinor);
            self::assertSame(1500, $current->delivery?->price->amountMinor);

            $currentDigest = AcceptedQuoteDigest::fromQuote($current);
            self::assertNotSame($staleDigest->value(), $currentDigest->value());

            $idemKey = IdempotencyKey::of('checkout-digest-'.$tag);
            $staleCommand = new PlaceOrder($cartId, $accepted->total, $idemKey, expectedQuoteDigest: $staleDigest);

            try {
                $this->placeOrder($company, $storeId, $channelId, $staleCommand);
                self::fail('Checkout::place accepted a stale AcceptedQuoteDigest despite changed composition.');
            } catch (QuoteCompositionChanged $error) {
                self::assertSame('sales.quote_composition_changed', $error->code());
                self::assertSame([], $error->context());
            }

            self::assertSame(0, $this->countOrdersForChannel($channelId));
            self::assertSame(0, $this->countReservationsForChannel($channelId));
            self::assertSame(0, $this->countReceiptsForKey($idemKey->value));
            $cartState = $this->inCompanyStore($company, $storeId, $channelId,
                static fn (Application $runtime): CartState => $runtime->make(Carts::class)->find($cartId)->state);
            self::assertSame(CartState::Open, $cartState);

            $confirmedCommand = new PlaceOrder(
                $cartId,
                $current->total,
                $idemKey,
                expectedQuoteDigest: AcceptedQuoteDigest::fromString($currentDigest->value()),
            );
            $placed = $this->placeOrder($company, $storeId, $channelId, $confirmedCommand);
            self::assertSame(10000, $placed->total->amountMinor);
            self::assertSame(8500, $placed->lines[0]->subtotal->amountMinor);
            self::assertSame(1500, $placed->delivery?->price->amountMinor);
            self::assertSame(1, $this->countOrdersForChannel($channelId));
            self::assertSame(1, $this->countReservationsForChannel($channelId));
            self::assertSame(1, $this->countReceiptsForKey($idemKey->value));

            $replayed = $this->placeOrder($company, $storeId, $channelId, new PlaceOrder(
                $cartId,
                $current->total,
                $idemKey,
                expectedQuoteDigest: AcceptedQuoteDigest::fromString($currentDigest->value()),
            ));
            self::assertSame($placed->id->value, $replayed->id->value);
            self::assertSame(1, $this->countOrdersForChannel($channelId));
            self::assertSame(1, $this->countReservationsForChannel($channelId));
            self::assertSame(1, $this->countReceiptsForKey($idemKey->value));

            foreach ([
                'different digest' => new PlaceOrder($cartId, $current->total, $idemKey, expectedQuoteDigest: $staleDigest),
                'without digest' => new PlaceOrder($cartId, $current->total, $idemKey),
            ] as $label => $conflictingCommand) {
                try {
                    $this->placeOrder($company, $storeId, $channelId, $conflictingCommand);
                    self::fail('Replay '.$label.' did not throw IdempotencyConflict.');
                } catch (IdempotencyConflict $error) {
                    self::assertSame('common.idempotency_conflict', $error->code());
                }
            }

            self::assertSame(1, $this->countOrdersForChannel($channelId));
            self::assertSame(1, $this->countReservationsForChannel($channelId));
            self::assertSame(1, $this->countReceiptsForKey($idemKey->value));

            $placedOrders[$company] = $placed;
        }

        self::assertNotSame($placedOrders[self::COMPANY_A]->id->value, $placedOrders[self::COMPANY_B]->id->value);

        $this->assertCompanyIsolation(
            self::COMPANY_A,
            $this->storeA,
            $this->channelA,
            self::COMPANY_B,
            $this->storeB,
            $this->channelB,
            $placedOrders[self::COMPANY_B],
        );
        $this->assertCompanyIsolation(
            self::COMPANY_B,
            $this->storeB,
            $this->channelB,
            self::COMPANY_A,
            $this->storeA,
            $this->channelA,
            $placedOrders[self::COMPANY_A],
        );
    }

    public function test_f8_3_checkout_gate_remains_disabled_without_worker_and_bindings(): void
    {
        $app = $this->runtime('crm_core_runtime');

        $taggedKinds = [];
        foreach ($app->tagged(CrmOperationIntentHandler::class) as $handler) {
            self::assertInstanceOf(CrmOperationIntentHandler::class, $handler);
            $taggedKinds[] = $handler->kind();
        }
        self::assertNotContains('commerce.checkout.place', $taggedKinds);

        $dispatcher = $app->make(CrmOperationIntentDispatcher::class);
        $handlersProperty = new ReflectionProperty($dispatcher, 'handlers');
        $handlers = $handlersProperty->getValue($dispatcher);
        self::assertIsArray($handlers);
        self::assertArrayNotHasKey('commerce.checkout.place', $handlers);

        self::assertTrue($this->admin->query("SELECT pg_catalog.to_regclass('sites.store_bindings') IS NULL")->fetchColumn());

        $commerceRoutes = array_values(array_filter(
            $app->make('router')->getRoutes()->getRoutes(),
            static fn ($route): bool => str_starts_with($route->uri(), 'api/v1/commerce/'),
        ));
        self::assertCount(30, $commerceRoutes);
        foreach ($commerceRoutes as $route) {
            self::assertStringNotContainsString('checkout', $route->uri());
        }
    }

    private function admin(string $name): PostgresAdmin
    {
        return new PostgresAdmin(
            self::liveValue('TEST_PGHOST'),
            self::liveValue('TEST_PGPORT'),
            $name,
            self::liveValue('TEST_PGUSERNAME'),
            getenv('TEST_PGPASSWORD') ?: '',
        );
    }

    private function runtime(string $role): Application
    {
        $app = $this->bootRuntime(static fn (array $route): PDO => (new PostgresConnector())->connect($route), $role, [
            'host' => self::liveValue('TEST_PGHOST'),
            'port' => (int) self::liveValue('TEST_PGPORT'),
            'database' => $this->database,
            'resource_ref' => 'account:'.self::ACCOUNT,
        ], self::liveValue('FLEXCRM_DB_PASSWORD_'.strtoupper($role)));
        $app->instance(VerticalRegistry::class, new CompiledVerticalRegistry());
        $app['config']->set('database.connections.tenant_queue.sslmode', 'prefer');

        return $app;
    }

    private function inCompany(string $company, callable $work): mixed
    {
        $app = $this->runtime('crm_core_runtime');
        $selection = $this->selection(
            $this->scopeRef(['companyId' => $company]),
            new BindingExpectation('account:'.self::ACCOUNT, self::INCARNATION, '1'),
        );

        return $app->make(TenantRuntime::class)->run($selection, new Purpose('tenant:http'), static function () use ($app, $work): mixed {
            $db = $app->make(ScopedDatabasePort::class);

            return $db->run(static fn () => $work($app, $db));
        });
    }

    private function inCompanyStore(string $company, string $storeId, string $channelId, callable $work): mixed
    {
        return $this->inCompany($company, static function (Application $app, ScopedDatabasePort $db) use ($company, $storeId, $channelId, $work): mixed {
            $scope = $app->make(StoreScopeGuard::class)->requireStore($company, $storeId, $channelId);

            return $work($app, $scope, $db);
        });
    }

    private function placeOrder(string $company, string $storeId, string $channelId, PlaceOrder $command): OrderView
    {
        return $this->inCompanyStore(
            $company,
            $storeId,
            $channelId,
            static fn (Application $runtime, array $scope, ScopedDatabasePort $db): OrderView => $runtime
                ->make(StateMachineSqlGuard::class)
                ->runGuarded(
                    'commerce.cart.convert',
                    ['commerce.cmz_carts'],
                    static fn (): OrderView => $runtime->make(Checkout::class)->place($command),
                    $db->connection(),
                ),
        );
    }

    /**
     * @return array{
     *     sellable: SellableRef,
     *     price_list_id: PriceListId,
     *     zone_id: ZoneId,
     *     method_id: MethodId,
     *     method_code: string,
     * }
     */
    private function seedCompanyStoreFixture(string $company, string $storeId, string $channelId, string $tag): array
    {
        return $this->inCompanyStore($company, $storeId, $channelId, static function (Application $app, array $scope) use ($channelId, $tag): array {
            $catalog = $app->make(ManageCatalogHandler::class);
            $product = $catalog->execute($scope, 'products', 'create', null, [
                'name' => 'Physical item '.$tag,
                'handle' => 'item-'.$tag,
                'sku' => 'sku-'.$tag,
                'product_kind' => 'physical',
            ]);
            $variantId = $product['variants'][0]['id'];
            $sellable = SellableRef::of('variant', $variantId);

            $priceList = $catalog->execute($scope, 'price-lists', 'create', null, [
                'name' => 'Prices '.$tag,
                'code' => 'prices-'.$tag,
                'prices' => [['variant_id' => $variantId, 'amount_minor' => '9000']],
            ]);

            $location = $app->make(Locations::class)->create(new CreateLocation('wh-'.$tag, 'Warehouse '.$tag));
            $app->make(StockSources::class)->assign(new AssignSource(new ChannelId($channelId), $location->id));
            $stockItem = $app->make(StockItems::class)->create(new CreateStockItem('stock-'.$tag, 'Stock '.$tag));
            $app->make(StockItems::class)->link(new LinkSellable($sellable, $stockItem->id, 1));
            $app->make(StockLevels::class)->receive(new ReceiveStock($stockItem->id, $location->id, 10));

            $zone = $app->make(Zones::class)->create(new CreateZone('ru-'.$tag, 'Russia '.$tag, [ZoneMember::country('RU')]));
            $methodCode = 'std-'.$tag;
            $method = $app->make(Methods::class)->create(new CreateMethod(
                code: $methodCode,
                name: new LocalizedText(['en' => 'Standard '.$tag]),
                carrier: 'manual',
                channels: [new ChannelId($channelId)],
                rates: [new ZoneRate($zone->id, Currency::of('RUB'), new RateSpec('flat', ['amount' => Money::ofMinor(1000, 'RUB')]))],
            ));

            return [
                'sellable' => $sellable,
                'price_list_id' => new PriceListId($priceList['id']),
                'zone_id' => $zone->id,
                'method_id' => $method->id,
                'method_code' => $methodCode,
            ];
        });
    }

    private function createDeliverableCart(
        string $company,
        string $storeId,
        string $channelId,
        SellableRef $sellable,
        string $methodCode,
    ): CartId {
        return $this->inCompanyStore($company, $storeId, $channelId, static function (Application $app) use ($channelId, $sellable, $methodCode): CartId {
            $carts = $app->make(Carts::class);
            $cart = $carts->create(new CreateCart(CommerceContext::for(new ChannelId($channelId), Currency::of('RUB'), 'en')));
            $carts->addLine(new AddCartLine($cart->id, $sellable, 1));
            $carts->setAddress(new SetCartAddress(
                $cart->id,
                AddressRole::Shipping,
                new Address('RU', 'RU-MOW', 'Moscow', '101000', ['Tverskaya 1'], 'Buyer', '+79990000000'),
            ));
            $carts->selectDelivery(new SelectDelivery($cart->id, $methodCode));

            return $cart->id;
        });
    }

    private function shiftCompositionSameTotal(
        string $company,
        string $storeId,
        string $channelId,
        PriceListId $priceListId,
        SellableRef $sellable,
        ZoneId $zoneId,
        MethodId $methodId,
    ): void {
        $this->inCompanyStore($company, $storeId, $channelId, static function (Application $app) use ($priceListId, $sellable, $zoneId, $methodId): void {
            $app->make(Prices::class)->set(new SetPrice($priceListId, $sellable, Money::ofMinor(8500, 'RUB')));
            $app->make(Methods::class)->setRates(new SetMethodRates($methodId, [
                new ZoneRate($zoneId, Currency::of('RUB'), new RateSpec('flat', ['amount' => Money::ofMinor(1500, 'RUB')])),
            ]));
        });
    }

    private function assertCompanyIsolation(
        string $company,
        string $ownStoreId,
        string $ownChannelId,
        string $foreignCompany,
        string $foreignStoreId,
        string $foreignChannelId,
        OrderView $foreignOrder,
    ): void {
        $this->inCompanyStore($company, $ownStoreId, $ownChannelId, static function (Application $app, array $ownScope, ScopedDatabasePort $db) use (
            $company,
            $ownStoreId,
            $foreignStoreId,
            $foreignChannelId,
            $foreignOrder,
        ): void {
            self::assertSame('crm_core_runtime', $db->connection()->scalar('SELECT current_user', [], false));
            $visibleCompanies = $db->connection()->table('commerce.tcom_company_stores')->useWritePdo()->pluck('company_id')->all();
            self::assertSame([$company], $visibleCompanies);

            $guard = $app->make(StoreScopeGuard::class);
            try {
                $guard->requireStore($company, $foreignStoreId, $foreignChannelId);
                self::fail('Foreign company store was admitted under crm_core_runtime.');
            } catch (DomainProblem $error) {
                self::assertSame(404, $error->httpStatus());
            }

            try {
                $guard->requireRecord($ownScope, 'orders', $foreignOrder->id->value);
                self::fail('Foreign company order was admitted via StoreScopeGuard.');
            } catch (DomainProblem $error) {
                self::assertSame(404, $error->httpStatus());
            }

            try {
                $app->make(Orders::class)->findByNumber(new StoreId($ownStoreId), $foreignOrder->number);
                self::fail('Foreign company order number resolved in own store.');
            } catch (OrderNotFound) {
                // Expected store-scoped isolation.
            }
        });

        try {
            $this->inCompany($company, static function (Application $app, ScopedDatabasePort $db) use ($foreignCompany): void {
                $db->connection()->table('commerce.tcom_deal_quote_links')->insert([
                    'company_id' => $foreignCompany,
                    'deal_id' => UuidV7::generate(),
                    'quote_kind' => 'negotiated_quote',
                    'commerz_quote_id' => UuidV7::generate(),
                ]);
            });
            self::fail('Cross-company insert into commerce.tcom_deal_quote_links bypassed RLS.');
        } catch (QueryException|PDOException $error) {
            $sqlState = $error->errorInfo[0] ?? $error->getCode();
            self::assertSame('42501', $sqlState);
        }
    }

    private function countOrdersForChannel(string $channelId): int
    {
        $stmt = $this->admin->prepare('SELECT count(*)::int FROM commerce.cmz_orders WHERE channel_id = ?');
        $stmt->execute([$channelId]);

        return (int) $stmt->fetchColumn();
    }

    private function countReservationsForChannel(string $channelId): int
    {
        $stmt = $this->admin->prepare('SELECT count(*)::int FROM commerce.cmz_stock_reservations WHERE channel_id = ?');
        $stmt->execute([$channelId]);

        return (int) $stmt->fetchColumn();
    }

    private function countReceiptsForKey(string $key): int
    {
        $stmt = $this->admin->prepare("SELECT count(*)::int FROM commerce.cmz_operation_receipts WHERE scope = 'sales.place_order' AND key = ?");
        $stmt->execute([$key]);

        return (int) $stmt->fetchColumn();
    }
}
