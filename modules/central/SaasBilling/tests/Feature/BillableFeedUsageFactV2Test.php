<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Feature;

use Billium\Contracts\Contracts\Codec;
use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Envelopes\MetricVersion;
use Billium\Contracts\Data\Money;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Contracts\Runner\TransactionContext;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runner\OperationSpec;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Database\RlsSessionContext;
use Billium\Core\Enums\Modules\ModuleOperationClass;
use Billium\Core\Enums\Runtime\FinancialMode;
use Billium\Core\Internal\Runner\DatabaseOperationRunner;
use Billium\Ledger\Data\Invoices\CreateInvoice;
use Billium\Ledger\Data\Invoices\InvoiceLineInput;
use Billium\Ledger\Data\Obligations\RecordObligation;
use Billium\Ledger\Data\Runtime\BillingAccountScope;
use Billium\Ledger\Internal\Repositories\InvoiceRepository;
use Billium\Ledger\Internal\Repositories\LedgerRepository;
use Billium\Platform\Contracts\Installation\RootAdmission;
use Billium\Platform\Internal\Idempotency\DatabaseIdempotencyStore;
use Billium\Usage\Internal\DatabaseUsage;
use Billium\Usage\Internal\Services\DatabaseSourceCompletenessIntake;
use Billium\Usage\Internal\Storage\AggregateStore;
use Billium\Usage\Internal\UnresolvedAttribution;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Domain\UsageFactV2Mapper;
use FlexCrm\Modules\SaasBilling\Infrastructure\BilliumRlsSessionBridge;
use FlexCrm\Modules\SaasBilling\Infrastructure\Usage\BilliumUsageFactV2Ingester;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\Group;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\BillableLine;

require_once __DIR__.'/BilliumSchemaAndPrivilegeAuditTest.php';

abstract class BillableFeedPostgresFixture extends BilliumDatabaseTestCase
{
    protected const string SPACE = '01940000-0000-7000-8000-000000000071';
    protected const string WINDOW = '01940000-0000-7000-8000-000000000072';
    protected const string OUTBOX = '01940000-0000-7000-8000-000000000073';
    protected const string SOURCE = 'tariffler';

    private ?Container $previousContainer = null;

    protected function tearDown(): void
    {
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
        }
        parent::tearDown();
    }

    protected static function caller(): Caller
    {
        $suffix = bin2hex(random_bytes(8));

        return new Caller('seller-'.$suffix, 'test', 'install-'.$suffix, 'p84', [self::SOURCE], ['saas-billing']);
    }

    /**
     * The database, runner, custody, idempotency, usage intake and RLS are real.
     * Only the authenticated host caller and root admission inputs are test fixtures.
     * @return array{BilliumUsageFactV2Ingester, DatabaseUsage, PostgresConnection, DatabaseManager, DatabaseOperationRunner}
     */
    protected function billium(Caller $caller): array
    {
        $pdo = $this->connect('cp_worker');
        $database = (string) $pdo->query('SELECT current_database()')->fetchColumn();
        $connection = new PostgresConnection($pdo, $database, '', ['name' => 'billing', 'username' => 'cp_worker']);
        $central = new PostgresConnection($this->connect('cp_worker'), $database, '', ['name' => 'central', 'username' => 'cp_worker']);
        $manager = $this->createStub(DatabaseManager::class);
        $manager->method('connection')->willReturnMap([['billing', $connection], ['central', $central]]);
        $manager->method('getConnections')->willReturn(['billing' => $connection, 'central' => $central]);

        $options = new BilliumOptions(connection: 'billing', schema: 'billing');
        $this->previousContainer ??= Container::getInstance();
        $application = new Container();
        $application->instance(\Illuminate\Contracts\Config\Repository::class, new Repository(['billium' => ['schema' => 'billing']]));
        Container::setInstance($application);
        $callers = $this->createStub(CallerContext::class);
        $callers->method('current')->willReturn($caller);
        $admission = $this->createStub(RootAdmission::class);
        $admission->method('admitSession')->willReturnCallback(
            static fn (TransactionContext $tx): ?int => $tx->spec()->mode->financial() ? 1 : null,
        );
        $admission->method('appendCommit')->willReturn(1);
        $admission->method('admitModules')->willReturnCallback(
            static fn (TransactionContext $tx): array => array_fill_keys($tx->spec()->modules, 1),
        );
        $runner = new DatabaseOperationRunner($connection, static fn (): CallerContext => $callers,
            new DatabaseIdempotencyStore($connection, 1000), $admission, schema: 'billing');
        $codec = Codec::forRevision(UsageFactV2Mapper::SPEC);
        $usage = new DatabaseUsage($manager, $runner, $callers, new UnresolvedAttribution(), $codec, $options);
        $ingester = new BilliumUsageFactV2Ingester($manager, $runner, $callers, $options,
            new BilliumRlsSessionBridge($manager, $callers, 'test'), new JcsCanonicalizer(), new UsageFactV2Mapper(),
            new DatabaseSourceCompletenessIntake($runner, $callers, new AggregateStore($manager, $callers, $options)));

        return [$ingester, $usage, $connection, $manager, $runner];
    }

    protected static function metric(Caller $caller): MetricVersion
    {
        $codec = Codec::forRevision(UsageFactV2Mapper::SPEC);
        $body = [
            'schema' => 'usage.metric.v1', 'sellerRef' => $caller->sellerRef, 'metricRef' => 'ai.credits',
            'metricVersion' => '1', 'unit' => 'credit', 'quantityPrecision' => 'decimal_24_9/1',
            'sourceSelection' => ['sources' => [self::SOURCE], 'filters' => []],
            'model' => ['id' => 'additive_sum', 'version' => 1], 'extraction' => ['kind' => 'decimal_field', 'field' => 'quantity'],
            'groupingDimensions' => [], 'attributionPolicy' => ['id' => 'immutable_host_snapshot', 'version' => 1],
            'effectiveCutoffPolicy' => ['id' => 'event_at', 'version' => 1],
            'correctionPolicy' => ['id' => 'replace_same_fact_revision', 'version' => 1],
            'latePolicy' => ['id' => 'original_period_adjustment', 'version' => 1],
            'finalityPolicy' => ['id' => 'source_watermark', 'version' => 1],
            'billableStream' => ['mode' => 'normalized_net_billable', 'policy' => 'exclusive_commercial_basis/1',
                'commercialBasisRef' => 'basis', 'normalizationRef' => 'mapping'],
        ];
        $body['digest'] = $codec->digest($body);
        $metric = $codec->decode($codec->canonicalize($body));
        self::assertInstanceOf(MetricVersion::class, $metric);

        return $metric;
    }

    protected static function line(string $metricDigest): BillableLine
    {
        $ref = new Ref('flexcrm', 'usage', self::SOURCE);
        $values = [
            'schema' => 'tariffler.billable-line.v1', 'space' => self::SPACE, 'window_id' => self::WINDOW,
            'out_seq' => '1', 'line_key' => 'one-overage', 'fact_id' => 'one-overage',
            'export_revision' => '1', 'unit' => 'credit', 'meter' => 'ai.credits', 'quantity' => '12525',
            'mapping_ref' => 'mapping', 'predecessor_digest' => null, 'commercial_basis' => 'basis',
            'from' => '2026-10-01T00:00:00Z', 'until' => '2026-11-01T00:00:00Z',
            'commercial_mapping' => [
                'metricVersion' => '1', 'metricDigest' => $metricDigest, 'customerRef' => 'customer', 'billingAccountRef' => 'payer',
                'subjectRef' => 'subject', 'componentRef' => 'component', 'agreementRef' => 'agreement', 'agreementRevision' => 1,
                'periodRef' => 'october', 'periodStart' => '2026-10-01T00:00:00Z', 'periodEnd' => '2026-11-01T00:00:00Z',
                'normalizationRef' => 'mapping', 'creditsPerUnit' => '0.0001',
            ],
        ];
        $payload = (new JcsCanonicalizer())->canonicalize(json_encode($values, JSON_THROW_ON_ERROR), zeroFloat: true);

        return new BillableLine(self::SPACE, self::OUTBOX, self::WINDOW, '1', 'one-overage', $ref, 'one-overage',
            '1', 'mapping', '12525', $payload, hash('sha256', $payload));
    }

    /** @return array{count: int, quantity: string, spec: string, unit: string} */
    protected static function usageBalance(PostgresConnection $connection, Caller $visibleTo): array
    {
        return $connection->transaction(static function () use ($connection, $visibleTo): array {
            RlsSessionContext::apply($connection, $visibleTo);
            $row = $connection->table('billing.billium_usage_fact')->useWritePdo()
                ->where('fact_id', 'one-overage')->selectRaw(<<<'SQL'
                    count(*) AS total, coalesce(sum(quantity), 0)::text AS quantity,
                    coalesce(min(body->>'schema'), '') AS spec, coalesce(min(body->>'unit'), '') AS unit
                    SQL)->first();

            return ['count' => (int) $row->total, 'quantity' => $row->quantity, 'spec' => $row->spec, 'unit' => $row->unit];
        });
    }

    /** Book the fixture's pinned per-credit tariff through real Billium ledger routines. */
    protected static function invoiceOverage(
        Caller $caller,
        PostgresConnection $connection,
        DatabaseManager $manager,
        DatabaseOperationRunner $runner,
    ): void {
        $usage = self::usageBalance($connection, $caller);
        $amount = self::kopeks($usage['quantity']);
        $scope = new BillingAccountScope($caller->sellerRef, $caller->environment, 'payer');
        $ledger = new LedgerRepository($manager, $runner);
        $invoices = new InvoiceRepository($manager, $runner, $ledger);
        $basis = 'sha256:'.hash('sha256', $caller->installationRef.':october:ai.credits');
        $obligation = new RecordObligation('01940000-0000-7000-8000-000000000074', $scope, 'october-overage', $basis,
            'customer', 'component', new Money($amount, Currency::of('RUB')), 'sha256:'.hash('sha256', 'kopeks-per-credit:200'));
        $invoice = new CreateInvoice('01940000-0000-7000-8000-000000000075', $scope, 'october-invoice', 'customer',
            [new InvoiceLineInput($obligation->obligationRef)]);
        $bill = new OperationSpec('ledger.record_obligation', $scope->sellerRef, $scope->environment, FinancialMode::Active,
            ModuleOperationClass::NewIntent, ['ledger', 'platform'], $obligation->commandKey, 'sha256:'.hash('sha256', $basis.':'.$amount),
            'ledger.record_obligation');
        $draft = new OperationSpec('ledger.create_invoice', $scope->sellerRef, $scope->environment, FinancialMode::Active,
            ModuleOperationClass::NewIntent, ['ledger', 'platform'], $invoice->commandKey, 'sha256:'.hash('sha256', $basis.':invoice'),
            'ledger.create_invoice');
        $runner->run($bill, static fn (TransactionContext $tx) => $ledger->execute($tx, $obligation))->orThrow();
        $runner->run($draft, static fn (TransactionContext $tx) => $invoices->execute($tx, $invoice))->orThrow();
    }

    /** @return list<int> */
    protected static function invoiceLines(PostgresConnection $connection, Caller $visibleTo): array
    {
        return $connection->transaction(static function () use ($connection, $visibleTo): array {
            RlsSessionContext::apply($connection, $visibleTo);

            return $connection->table('billing.billium_invoice_line')->useWritePdo()
                ->orderBy('id')->pluck('amount_minor')->map(static fn ($minor): int => (int) $minor)->all();
        });
    }

    protected static function kopeks(string $quantity): int
    {
        return BigDecimal::of($quantity)->multipliedBy('200')->toScale(0, RoundingMode::HalfUp)->toInt();
    }
}

final class BillableFeedUsageFactV2Test extends BillableFeedPostgresFixture
{
    public function test_v2027_credit_contract_is_exact_and_rejects_older_revisions(): void
    {
        $caller = self::caller();
        $line = self::line(self::metric($caller)->digest);
        $values = json_decode($line->payload, true, flags: JSON_THROW_ON_ERROR);
        $body = (new UsageFactV2Mapper())->map($values, $caller->sellerRef, self::SOURCE, $line->outboxId, $line->digest, null);
        $codec = Codec::forRevision(UsageFactV2Mapper::SPEC);
        $body['digest'] = $codec->digest($body);
        $wire = $codec->canonicalize($body);
        $fact = $codec->decode($wire);
        self::assertInstanceOf(\Billium\Contracts\Data\Envelopes\UsageFactV2::class, $fact);
        self::assertSame('usage.fact.v2', $fact->schema);
        self::assertSame('credit', $fact->unit);
        self::assertSame('1.2525', $fact->value->quantity);
        self::assertSame(251, self::kopeks($fact->value->quantity));

        $this->expectException(\Billium\Contracts\Exceptions\ProblemException::class);
        Codec::forRevision('2026-12')->decode($wire);
    }

    public function test_storage_and_seat_overages_use_pinned_credit_conversion(): void
    {
        $caller = self::caller();
        $line = self::line(self::metric($caller)->digest);
        $values = json_decode($line->payload, true, flags: JSON_THROW_ON_ERROR);
        $mapper = new UsageFactV2Mapper();
        foreach (['storage.active_bytes' => 'byte', 'org.seats' => 'seat'] as $meter => $nativeUnit) {
            $fact = $mapper->map(array_replace($values, ['meter' => $meter, 'unit' => $nativeUnit]),
                $caller->sellerRef, self::SOURCE, $line->outboxId, $line->digest, null);
            self::assertSame($meter, $fact['metricRef']);
            self::assertSame('credit', $fact['unit']);
            self::assertSame('1.2525', $fact['value']['quantity']);
        }
    }

    public function test_scale_overflow_never_rounds_away_a_fraction_of_credit(): void
    {
        $mapper = new UsageFactV2Mapper();
        self::assertSame('999999999999999999999999.999999999',
            $mapper->creditQuantity('999999999999999999999999.999999999', '1'));
        $this->expectException(\InvalidArgumentException::class);
        $mapper->creditQuantity('0.000000001', '0.1');
    }

    #[Group('postgres')]
    public function test_group_b_rls_and_exact_committed_credit_quantity(): void
    {
        $caller = self::caller();
        [$ingester, $usage, $db, $manager, $runner] = $this->billium($caller);
        $metric = self::metric($caller);
        $usage->registerMetric($metric);
        $line = self::line($metric->digest);

        self::assertSame($ingester->ingest($line, self::SOURCE), $ingester->ingest($line, self::SOURCE));
        self::assertSame([
            'count' => 1, 'quantity' => '1.252500000', 'spec' => 'usage.fact.v2', 'unit' => 'credit',
        ], self::usageBalance($db, $caller));
        self::assertSame(0, self::usageBalance($db, self::caller())['count']);
        self::assertSame(0, self::usageBalance($db, new Caller($caller->sellerRef, 'live', $caller->installationRef, $caller->actorRef))['count']);
        self::invoiceOverage($caller, $db, $manager, $runner);
        self::assertSame([251], self::invoiceLines($db, $caller));
    }
}
