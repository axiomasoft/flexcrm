<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Subscriptions;

use Commerz\Money\Money;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Checkout\Data\AcceptedQuoteDigest;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Exceptions\QuoteCompositionChanged;
use Commerz\Sales\Errors\Enums\SalesErrorCode;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Testing\PostgresAdmin;
use FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity\IdentityFeatureHarness;
use FlexCrm\Modules\Billing\Application\Actions\FinalizePaymentSettlementAction;
use FlexCrm\Modules\Billing\Application\Actions\FinalizePaymentSettlementInput;
use FlexCrm\Modules\Billing\Application\Services\BillingOrchestrationService;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Application\Services\MultiSellerOrderSplitterService;
use FlexCrm\Modules\Billing\Domain\Events\SubledgerJournalReadyV1;
use FlexCrm\Modules\Billing\Domain\ValueObjects\BillingCycle;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteRequest;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use FlexCrm\Modules\Billing\Infrastructure\Outbox\SubledgerJournalWriter;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgPricingQuoteRepository;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgInvoiceRepository;
use FlexCrm\Modules\Billing\Tests\Support\QuoteInvoiceFixture;
use FlexCrm\Modules\Entitlements\Domain\Contracts\CatalogRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgCatalogRepository;
use Flex\Sdk\Operations\OperationContext;
use Flex\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/GlobalIdentity/IdentityInvariantsH1H4Test.php';
require_once __DIR__.'/BilliumOperatorFixture.php';
require_once dirname(__DIR__, 5).'/modules/central/Billing/tests/Support/QuoteInvoiceFixture.php';

#[Group('identity-integration')]
final class CommerzUpgradeTest extends TestCase
{
    private const string ORDERS = '/api/v1/storefront/orders';

    public function test_legacy_place_order_constructor_without_digest_and_s21_boundary_in_central(): void
    {
        self::assertTrue(class_exists(AcceptedQuoteDigest::class));
        self::assertTrue(class_exists(QuoteCompositionChanged::class));
        self::assertSame('sales.quote_composition_changed', SalesErrorCode::QuoteCompositionChanged->value);
        self::assertSame('sales.quote_composition_changed', (new QuoteCompositionChanged())->code());

        $placeOrder = new PlaceOrder(
            cart: CartId::fromString(UuidV7::generate()),
            expectedTotal: Money::ofMinor(1000, 'RUB'),
        );
        self::assertNull($placeOrder->expectedQuoteDigest);

        $centralDir = dirname(__DIR__, 3);
        $app = IdentityFeatureHarness::bootWithRestoredHandlers(static function () use ($centralDir): Application {
            $app = require $centralDir.'/bootstrap/app.php';
            $app->make(ConsoleKernel::class)->bootstrap();

            return $app;
        });

        $config = $app->make('config');
        self::assertFalse($config->get('commerz.auto_load_migrations'));
        self::assertFalse($config->get('packman.schema.auto_load_migrations'));

        /** @var list<string> $paths */
        $paths = $app->make('migrator')->paths();
        foreach ($paths as $path) {
            $normalized = str_replace('\\', '/', $path);
            self::assertStringNotContainsString('/vendor/', $normalized, 'S21 violation: vendor migration path registered.');
            self::assertStringNotContainsString('/.private-vendor/', $normalized, 'S21 violation: private vendor migration path registered.');
        }

        $lockPath = $centralDir.'/composer.lock';
        self::assertFileExists($lockPath);
        $lock = json_decode((string) file_get_contents($lockPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($lock);
        $lockPackages = array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []);
        foreach ($lockPackages as $pkg) {
            self::assertNotSame(
                'axiomasoft/commerz-subscriptions',
                $pkg['name'] ?? null,
                'axiomasoft/commerz-subscriptions must not appear in apps/central/composer.lock.',
            );
        }

        $installedPath = $centralDir.'/vendor/composer/installed.json';
        self::assertFileExists($installedPath);
        $installed = json_decode((string) file_get_contents($installedPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($installed);
        $installedPackages = isset($installed['packages']) && is_array($installed['packages'])
            ? $installed['packages']
            : $installed;
        foreach ($installedPackages as $pkg) {
            self::assertNotSame(
                'axiomasoft/commerz-subscriptions',
                $pkg['name'] ?? null,
                'axiomasoft/commerz-subscriptions must not appear in apps/central/vendor/composer/installed.json.',
            );
        }
    }

    public function test_storefront_orders_http_flow_is_idempotent_and_rejects_conflicting_payload(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $app = $fixture->app;
            $manifest = PgCatalogRepository::loadCatalogManifestFile($app->basePath('../../architecture/catalogs/tariff-catalog.v2.json'));
            $catalog = $this->createMock(CatalogRepository::class);
            $catalog->expects(self::once())->method('findPublishedVersion')->willReturn($manifest['version']);
            $catalog->expects(self::once())->method('findComponentBySlot')
                ->with($manifest['version']['id'], 'plan:base')
                ->willReturn(array_column($manifest['components'], null, 'slot_key')['plan:base']);
            $app->instance(CatalogRepository::class, $catalog);

            $owner = $fixture->identity();
            $fixture->db->table('identity.cp_identities')->where('id', $owner)->update(['email_verified_at' => now()]);
            self::assertSame([], $fixture->login()['accounts']);

            $cart = ['lines' => [['seats' => 10], ['seats' => 3]]];
            $headers = ['Idempotency-Key' => UuidV7::generate()];

            $first = $fixture->call('POST', self::ORDERS, $cart, $headers);
            self::assertSame(200, $first->getStatusCode(), $first->getContent());
            $order = $fixture->body($first);
            self::assertSame('quoted', $order['status']);
            self::assertCount(2, array_unique(array_column($order['quote']['lines'], 'account_id')));
            self::assertSame(2, $fixture->db->table('provisioning.cp_account_reservations')->count());

            $replay = $fixture->call('POST', self::ORDERS, $cart, $headers);
            self::assertSame(200, $replay->getStatusCode(), $replay->getContent());
            self::assertSame($order['order_id'], $fixture->body($replay)['order_id']);
            self::assertSame(2, $fixture->db->table('provisioning.cp_account_reservations')->count());
            self::assertCount(1, $fixture->body($fixture->call('GET', self::ORDERS))['orders']);

            $conflict = $fixture->call('POST', self::ORDERS, ['lines' => [['seats' => 1]]], $headers);
            self::assertSame(409, $conflict->getStatusCode(), $conflict->getContent());
            self::assertSame(2, $fixture->db->table('provisioning.cp_account_reservations')->count());
            self::assertCount(1, $fixture->body($fixture->call('GET', self::ORDERS))['orders']);
        }, additionalMigrations: [
            '2026_12_16_000001_create_account_reservations.php',
            '2026_12_16_000002_create_checkout_orders.php',
        ]);
    }

    public function test_finalize_payment_settlement_and_billing_orchestration_consume_locked_quote_once(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $owner = $fixture->identity();
            $account = $fixture->account($owner, 'commerz-upgrade');
            $accountId = $account['account'];
            $baseRevisionId = UuidV7::generate();
            $catalogVersionId = $this->seedPublishedCatalogVersion($fixture->db);

            $db = $fixture->db;
            $quoteRepo = new PgPricingQuoteRepository($db, $fixture->app->make(StateMachineSqlGuard::class));
            $billiumAdapter = new PgInvoiceRepository($db, $fixture->app->make(StateMachineSqlGuard::class));
            $journalWriter = new SubledgerJournalWriter($db);
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

            $calculator = new HamiltonTariffPriceCalculator(
                quotes: $quoteRepo,
                invoices: $billiumAdapter,
                clock: static fn (): DateTimeImmutable => $now,
            );
            $orchestration = new BillingOrchestrationService(
                calculator: $calculator,
                splitter: new MultiSellerOrderSplitterService(),
                invoices: $billiumAdapter,
                recordSubledgerJournal: static function (SubledgerJournalReadyV1 $event) use ($journalWriter): void {
                    $journalWriter->record($event);
                },
            );
            $action = new FinalizePaymentSettlementAction($orchestration, $quoteRepo, $calculator);

            $quoteRequest = new TariffQuoteRequest(
                accountId: $accountId,
                catalogVersionId: $catalogVersionId,
                billingCycle: BillingCycle::Monthly,
                sellerTaxRegime: TaxRegime::Vat22,
                effectiveAt: $now,
                items: [
                    [
                        'slot_key' => 'plan:base',
                        'quantity' => 10,
                        'tier_mode' => 'flat_unit',
                        'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 79000]],
                        'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                    ],
                ],
                softwareRegistryExempt: true,
                baseRevisionId: $baseRevisionId,
                lockQuote: true,
            );

            $lockedQuote = $db->transaction(static function () use ($db, $accountId, $calculator, $quoteRequest) {
                $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId]);

                return $calculator->calculate($quoteRequest);
            });
            self::assertNotNull($lockedQuote->quoteId);

            $invoiceId = $db->transaction(static function () use ($db, $accountId, $billiumAdapter, $lockedQuote): string {
                $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId]);
                $invoiceId = QuoteInvoiceFixture::draft($billiumAdapter, $lockedQuote);
                QuoteInvoiceFixture::verified($db, $billiumAdapter, $accountId, $invoiceId);

                return $invoiceId;
            });
            $operationId = UuidV7::generate();
            $output = $db->transaction(static function () use ($db, $accountId, $owner, $operationId, $baseRevisionId, $lockedQuote, $action, $invoiceId) {
                $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId]);

                return $action->execute(
                    new FinalizePaymentSettlementInput(
                        invoiceId: $invoiceId,
                        quoteId: $lockedQuote->quoteId,
                        expectedJcsHash: $lockedQuote->quoteJcsHash,
                        currentBaseRevisionId: $baseRevisionId,
                    ),
                    self::context($accountId, $owner, $operationId, 'settle-'.$lockedQuote->quoteId),
                );
            });

            self::assertSame('settled', $output->status);
            self::assertSame($lockedQuote->quoteId, $output->quoteId);
            self::assertSame(SubledgerJournalReadyV1::EVENT_NAME, $output->subledgerEventType);
            self::assertSame($lockedQuote->totalNet->toInt(), $output->totalNetMinor);
            self::assertSame($lockedQuote->totalVat->toInt(), $output->totalVatMinor);
            self::assertSame($lockedQuote->totalGross->toInt(), $output->totalGrossMinor);
            self::assertGreaterThanOrEqual(1, $output->orderGroupCount);

            $db->transaction(static function () use ($db, $accountId, $lockedQuote, $operationId, $output): void {
                $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId]);

                $storedQuote = $db->selectOne(
                    'SELECT status, consumed_invoice_id FROM entitlements.cp_pricing_quotes WHERE id = CAST(? AS uuid)',
                    [$lockedQuote->quoteId],
                    false,
                );
                self::assertNotNull($storedQuote);
                self::assertSame('consumed', $storedQuote->status);
                self::assertSame($output->invoiceId, $storedQuote->consumed_invoice_id);

                $invoices = $db->select(
                    'SELECT id, status FROM billing.billium_ar_invoices WHERE account_id = CAST(? AS uuid)',
                    [$accountId],
                    false,
                );
                self::assertCount(1, $invoices);
                self::assertSame('settled', $invoices[0]->status);

                $outbox = $db->selectOne(
                    'SELECT event_type, invoice_id FROM billing.billium_subledger_outbox WHERE account_id = CAST(? AS uuid) AND operation_id = ?',
                    [$accountId, $operationId],
                    false,
                );
                self::assertNotNull($outbox);
                self::assertSame(SubledgerJournalReadyV1::EVENT_NAME, $outbox->event_type);
                self::assertSame($output->invoiceId, $outbox->invoice_id);
            });

            // Replay with the same quoteId -> 409 billing.pricing_quote_expired_or_stale
            $this->assertQuoteConflict(static function () use ($db, $accountId, $owner, $baseRevisionId, $lockedQuote, $action, $invoiceId): void {
                $db->transaction(static function () use ($db, $accountId, $owner, $baseRevisionId, $lockedQuote, $action, $invoiceId): void {
                    $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId]);
                    $unused = $action->execute(
                        new FinalizePaymentSettlementInput(
                            invoiceId: $invoiceId,
                            quoteId: $lockedQuote->quoteId,
                            expectedJcsHash: $lockedQuote->quoteJcsHash,
                            currentBaseRevisionId: $baseRevisionId,
                        ),
                        self::context($accountId, $owner, UuidV7::generate(), 'replay-'.$lockedQuote->quoteId),
                    );
                    unset($unused);
                });
            });

            // Separate fresh locked quote with tampered expectedJcsHash -> 409 billing.pricing_quote_expired_or_stale
            $secondQuote = $db->transaction(static function () use ($db, $accountId, $calculator, $quoteRequest) {
                $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId]);

                return $calculator->calculate($quoteRequest);
            });
            self::assertNotNull($secondQuote->quoteId);

            $tamperedHash = hash('sha256', 'tampered-'.$secondQuote->quoteJcsHash);
            $this->assertQuoteConflict(static function () use ($db, $accountId, $owner, $baseRevisionId, $secondQuote, $tamperedHash, $action, $invoiceId): void {
                $db->transaction(static function () use ($db, $accountId, $owner, $baseRevisionId, $secondQuote, $tamperedHash, $action, $invoiceId): void {
                    $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId]);
                    $unused = $action->execute(
                        new FinalizePaymentSettlementInput(
                            invoiceId: $invoiceId,
                            quoteId: $secondQuote->quoteId,
                            expectedJcsHash: $tamperedHash,
                            currentBaseRevisionId: $baseRevisionId,
                        ),
                        self::context($accountId, $owner, UuidV7::generate(), 'tampered-'.$secondQuote->quoteId),
                    );
                    unset($unused);
                });
            });

            $db->transaction(static function () use ($db, $accountId, $secondQuote): void {
                $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId]);
                self::assertSame(
                    1,
                    (int) $db->scalar(
                        'SELECT COUNT(*) FROM billing.billium_ar_invoices WHERE account_id = CAST(? AS uuid)',
                        [$accountId],
                    ),
                );
                self::assertSame(
                    'locked',
                    $db->scalar(
                        'SELECT status FROM entitlements.cp_pricing_quotes WHERE id = CAST(? AS uuid)',
                        [$secondQuote->quoteId],
                    ),
                );
            });
        }, additionalMigrations: [
            '2026_12_01_000604_create_entitlements_catalog_v2_and_seat_pools.php',
            '2026_12_01_000605_create_pricing_quotes_billing_rls_and_ai_metering.php',
            '2027_01_02_000001_bind_billium_invoice_settlement.php',
            '2026_12_16_000001_create_account_reservations.php',
            '2026_12_16_000002_create_checkout_orders.php',
        ]);
    }

    public function testBilliumInvoiceOperatorSeparatesIssuanceFromVerifiedPackSettlement(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $fixture): void {
            $account = $fixture->account($fixture->identity(), 'billium-operator')['account'];
            $catalog = $this->seedPublishedCatalogVersion($fixture->db);
            BilliumOperatorFixture::exercise($fixture, $account, $catalog);
        }, additionalMigrations: [
            '2026_12_01_000604_create_entitlements_catalog_v2_and_seat_pools.php',
            '2026_12_01_000605_create_pricing_quotes_billing_rls_and_ai_metering.php',
            '2027_01_02_000001_bind_billium_invoice_settlement.php',
        ]);
    }

    private function seedPublishedCatalogVersion(Connection $db): string
    {
        $catalog = (new PostgresAdmin(
            (string) getenv('TEST_PGHOST'),
            (string) getenv('TEST_PGPORT'),
            $db->getDatabaseName(),
            (string) getenv('TEST_PGUSERNAME'),
            getenv('TEST_PGPASSWORD') ?: '',
        ))->catalog();

        $id = UuidV7::generate();
        $stmt = $catalog->pdo()->prepare(
            "INSERT INTO entitlements.cp_catalog_versions (id, version_number, schema_version, manifest_sha256, status, published_at)
             VALUES (CAST(? AS uuid), ?, '2.0', ?, 'published', pg_catalog.clock_timestamp())",
        );
        $stmt->execute([$id, random_int(1000, 999999), hash('sha256', $id)]);

        return $id;
    }

    /**
     * @param callable(): void $callback
     */
    private function assertQuoteConflict(callable $callback): void
    {
        try {
            $callback();
            self::fail('Expected DomainProblem(billing.pricing_quote_expired_or_stale) was not thrown.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('billing.pricing_quote_expired_or_stale', $problem->errorCode);
        }
    }

    private static function context(
        string $accountId,
        string $actorId,
        string $operationId,
        string $idempotencyKey,
    ): OperationContext {
        return new OperationContext(
            appId: 'central',
            accountId: SdkUuidV7::fromString($accountId),
            activeScopeId: null,
            scopeMode: 'none',
            visibleScopeIds: [],
            actorId: SdkUuidV7::fromString($actorId),
            activeRoleId: null,
            scopePath: null,
            licensedAppSlots: [],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString($operationId),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
            deadline: hrtime(true) + 30_000_000_000,
            channel: 'in_process',
        );
    }
}
