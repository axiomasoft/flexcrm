<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Feature;

use Billium\Contracts\Contracts\Codec;
use Billium\Contracts\Data\Envelopes\MetricVersion;
use Billium\Contracts\Data\Envelopes\UsageFactV2;
use Billium\Contracts\Enums\ProblemCode;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Configuration\ModulesOptions;
use Billium\Core\Configuration\OptionalModuleOptions;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runner\TransactionContext;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Database\RlsSessionContext;
use Billium\Core\Internal\Runner\DatabaseOperationRunner;
use Billium\Ledger\Contracts\Ledger;
use Billium\Ledger\Data\Invoices\CreateInvoice;
use Billium\Ledger\Data\Invoices\InvoiceLineInput;
use Billium\Ledger\Data\Invoices\IssueInvoice;
use Billium\Ledger\Data\Runtime\BillingAccountScope;
use Billium\Ledger\Laravel\LedgerServiceProvider;
use Billium\Platform\Contracts\Installation\RootAdmission;
use Billium\Platform\Internal\Idempotency\DatabaseIdempotencyStore;
use Billium\Rating\Contracts\PriceVersionStore;
use Billium\Rating\Contracts\RatingBooking;
use Billium\Rating\Contracts\RatingCorrection;
use Billium\Rating\Contracts\RatingPreparer;
use Billium\Rating\Contracts\TaxCorrectionPolicyFrontier;
use Billium\Rating\Contracts\TaxSnapshotPort;
use Billium\Rating\Data\Correction\ApplyCorrection;
use Billium\Rating\Data\Correction\PrepareCorrection;
use Billium\Rating\Data\Correction\PreparedCorrection;
use Billium\Rating\Data\Pricing\FixedTerms;
use Billium\Rating\Data\Pricing\PerUnitTerms;
use Billium\Rating\Data\Pricing\PriceVersion;
use Billium\Rating\Data\Pricing\QuantityRules;
use Billium\Rating\Data\Rating\BookRatedBasis;
use Billium\Rating\Data\Rating\PreparedRating;
use Billium\Rating\Data\Rating\PrepareRating;
use Billium\Rating\Data\Tax\TaxCorrectionPolicySnapshot;
use Billium\Rating\Data\Tax\TaxCorrectionRequest;
use Billium\Rating\Data\Tax\TaxResolutionRequest;
use Billium\Rating\Data\Tax\TaxSnapshot;
use Billium\Rating\Enums\CorrectionKind;
use Billium\Rating\Enums\IncrementMode;
use Billium\Rating\Enums\ReleasePolicy;
use Billium\Rating\Enums\RoundingMode;
use Billium\Rating\Enums\RoundingStage;
use Billium\Rating\Enums\StrategyId;
use Billium\Rating\Enums\TaxMode;
use Billium\Rating\Enums\TaxSnapshotKind;
use Billium\Rating\Internal\Canonical\CanonicalJson as RatingCanonicalJson;
use Billium\Rating\Internal\Math\IntegerRounding;
use Billium\Rating\Laravel\RatingServiceProvider;
use Billium\Schedule\Contracts\OccurrenceService;
use Billium\Schedule\Data\Commands\ApplyScheduleRevision;
use Billium\Schedule\Data\Commands\EnsureOccurrence;
use Billium\Schedule\Data\PeriodPolicy;
use Billium\Schedule\Data\ScheduleRevisionTerms;
use Billium\Schedule\Enums\OccurrencePurpose;
use Billium\Schedule\Laravel\ScheduleServiceProvider;
use Billium\Usage\Contracts\AggregationService;
use Billium\Usage\Contracts\SourceCompletenessIntake;
use Billium\Usage\Contracts\UsageAttribution;
use Billium\Usage\Data\AttributionSnapshot;
use Billium\Usage\Data\Commands\RecordSourceCompleteness;
use Billium\Usage\Data\FreezeAggregate;
use Billium\Usage\Data\SourceCompleteness;
use Billium\Usage\Data\WindowSelector;
use Billium\Usage\Enums\CompletenessStatus;
use Billium\Usage\Internal\DatabaseUsage;
use Billium\Usage\Internal\Services\DatabaseSourceCompletenessIntake;
use Billium\Usage\Internal\Storage\AggregateStore;
use Billium\Usage\Laravel\UsageServiceProvider;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Application\RelayBillableFeedHandler;
use FlexCrm\Modules\Billing\Contracts\UsageRelay;
use FlexCrm\Modules\Billing\Domain\UsageFactV2Mapper;
use FlexCrm\Modules\Billing\Infrastructure\BilliumRlsSessionBridge;
use FlexCrm\Modules\Billing\Infrastructure\SaasBillingServiceProvider;
use FlexCrm\Modules\Billing\Infrastructure\Usage\BillableFeedRelayAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Usage\BilliumUsageFactV2Ingester;
use FlexCrm\Modules\Billing\Infrastructure\Usage\Ed25519WindowClosureVerifier;
use FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosure;
use FlexCrm\Modules\Entitlements\Infrastructure\Ed25519WindowClosureSigner;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmBillingRouteSupport;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigContract;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Delivery\DatabaseDeliveryEvidence;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;
use Throwable;

/**
 * Q15b live PostgreSQL 19 rehearsal (Z10, E5.2, E5.3, E5.4) without modifying production source:
 * - Flex UsageFactV2Mapper applicability (rejects token; pins 2027-01 vs Billium 2026-10 / 2026-12)
 * - Billium 2026-10 (fact.v1 decodes token, v2/per_unit@2 rejected) vs 2026-12 (token + per_unit@2 + BC-ENV-45)
 * - Z10 / E5.4/unqualified: FlexCrmBillingRouteSupport returns null, B rejected before dispatch with 200 remaining
 * - Z10 / E5.4/original + after-move: Tariffler (A=800, B=500 -> B=450 after M1->M2 switch) -> Flex Relay (g1/g2, ack=v2,
 *   Ed25519 closure, unconfirmed observation refusal) -> Billium Usage/Freeze/Rating/Booking/Invoice/CreditNote
 *   (60 -> 50, single credit note -10 on M1, INV-1 unchanged at 60, M2=0, duplicate rev2 & rollback check: no 3rd doc)
 * - E5.4 independent copies: B=500->150 (restores 50 included, 0 billable) and B=500->540 (40 unresolved blocks SealWindow)
 * - E5.3 rounding (300->60, 250->50, 253->51, HALF_EVEN ties) and zero revision (300->0, 1 credit note, replay no-op)
 * - E5.2 positive money (2700s*2 + 700 fixed = 6100, 2 bases, replay no-op) and incomplete groups (freeze refused)
 */
#[Group('postgres')]
final class BillableFeedRelayQ15bPostgresTest extends TestCase
{
    private const string SELLER = 'seller-q15b';

    private const string INSTALLATION = 'install-q15b-primary';

    private const string SOURCE = 'tariffler';

    private const string KEY_ID = 'flexcrm:ed25519:2026-12:q15b-test';

    private const string SEARCH_PATH = 'provisioning, identity, entitlements, billing, ai_metering, integration, ext, pg_temp';

    private ?PostgresConnection $workerDb = null;

    private ?PostgresConnection $billingDb = null;

    private ?PostgresConnection $directDb = null;

    private ?PostgresConnection $ownerDb = null;

    private ?Container $previousContainer = null;

    private ?string $keysDir = null;

    private string $lastCommandDigest = '';

    private DateTimeImmutable $startsAt;

    private DateTimeImmutable $endsAt;

    private DateTimeImmutable $now;

    private FundingCalendar $calendar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->bootEnvironment();
        $nowDb = CommandJournal::now($this->workerDb());
        $this->startsAt = $nowDb->modify('-1 hour')->setTime((int) $nowDb->format('H'), 0, 0);
        $this->endsAt = $this->startsAt->modify('+1 month');
        $this->now = $this->endsAt->modify('+1 hour');
        $this->calendar = new FundingCalendar(new Ref('flexcrm', 'calendar', 'monthly'), '1', 'UTC');
        $this->seedSigningKey();
        $this->revokeLegacyOutboxUpdate();
    }

    protected function tearDown(): void
    {
        try {
            $this->ownerDb?->statement('GRANT UPDATE (ack_digest, ack_receipt, ack_conflicted) ON entitlements.trf_outbox TO cp_worker');
        } catch (Throwable) {
        }
        foreach ([$this->workerDb, $this->billingDb, $this->directDb, $this->ownerDb] as $conn) {
            if ($conn !== null) {
                try {
                    while ($conn->transactionLevel() > 0) {
                        $conn->rollBack();
                    }
                } catch (Throwable) {
                }
            }
        }
        if ($this->keysDir !== null && is_dir($this->keysDir)) {
            foreach (glob($this->keysDir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->keysDir);
        }
        if ($this->billingDb !== null) {
            try {
                $this->billingDb->statement("SELECT set_config('billium.seller_ref', '', false), set_config('billium.environment', '', false), set_config('billium.installation_ref', '', false)");
            } catch (Throwable) {
            }
        }
        $this->workerDb = null;
        $this->billingDb = null;
        $this->directDb = null;
        $this->ownerDb = null;
        $this->keysDir = null;
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
        }
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_flex_usage_fact_v2_mapper_and_billium_version_boundaries(): void
    {
        $mapper = new UsageFactV2Mapper();
        $baseLine = [
            'schema' => 'tariffler.billable-line.v1',
            'space' => (string) Str::uuid(),
            'window_id' => (string) Str::uuid(),
            'out_seq' => '1',
            'fact_id' => 'f-1',
            'export_revision' => '1',
            'meter' => 'ai.credits',
            'unit' => 'credit',
            'quantity' => '100',
            'mapping_ref' => 'map-1',
            'commercial_basis' => 'basis-1',
            'from' => '2026-10-01T00:00:00Z',
            'until' => '2026-11-01T00:00:00Z',
            'commercial_mapping' => [
                'metricVersion' => '1',
                'metricDigest' => 'sha256:'.str_repeat('a', 64),
                'customerRef' => 'cust-1',
                'billingAccountRef' => 'M1',
                'subjectRef' => 'subj-1',
                'componentRef' => 'comp-1',
                'agreementRef' => 'agr-1',
                'agreementRevision' => 1,
                'periodRef' => '2026-10',
                'periodStart' => '2026-10-01T00:00:00Z',
                'periodEnd' => '2026-11-01T00:00:00Z',
                'normalizationRef' => 'norm-1',
                'creditsPerUnit' => '1',
            ],
        ];
        $mapped = $mapper->map($baseLine, self::SELLER, self::SOURCE, 'outbox-1', str_repeat('b', 64), null);
        self::assertSame('credit', $mapped['unit']);
        self::assertSame('usage.fact.v2', $mapped['schema']);

        try {
            $mapper->map(array_replace($baseLine, ['meter' => 'ai.tokens', 'unit' => 'token']), self::SELLER, self::SOURCE, 'outbox-2', str_repeat('c', 64), null);
            self::fail('Expected Flex UsageFactV2Mapper to reject unit=token.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Unknown billable meter', $e->getMessage());
        }

        self::assertSame('2027-01', UsageFactV2Mapper::SPEC);
        try {
            Codec::forRevision(UsageFactV2Mapper::SPEC);
            self::fail('Expected pinned billium-php to reject 2027-01.');
        } catch (ProblemException $e) {
            self::assertSame(ProblemCode::SchemaUnsupported, $e->problem);
        }

        // E5.3/versions: 2026-10 decodes legacy usage.fact.v1 with token, but rejects v2 token.
        $c202610 = Codec::forRevision('2026-10');
        self::assertNotContains('token', $c202610->supportedUnits());
        $v1Body = [
            'schema' => 'usage.fact.v1',
            'sellerRef' => self::SELLER,
            'source' => self::SOURCE,
            'factId' => 'legacy-v1-token',
            'revision' => 1,
            'metricRef' => 'ai.tokens',
            'metricVersion' => '1',
            'unit' => 'token',
            'quantity' => '300',
            'semantics' => 'additive',
            'subjectRef' => 'B',
            'interval' => ['start' => $this->startsAt->format('Y-m-d\TH:i:s\Z'), 'end' => $this->endsAt->format('Y-m-d\TH:i:s\Z')],
            'eventAt' => '2026-10-15T12:00:00Z',
            'observedAt' => '2026-10-15T12:00:05Z',
            'provenance' => ['collector' => 'test', 'version' => '1', 'sourceRef' => 'q15b-v1'],
        ];
        $v1Body['digest'] = $c202610->digest($v1Body);
        $decodedV1 = $c202610->decode($c202610->canonicalize($v1Body));
        self::assertSame('usage.fact.v1', $decodedV1->schema);

        $v2TokenBody = $this->tokenFactV2Body(self::SELLER, self::SOURCE, 'f-tok', 1, '300', 'sha256:'.str_repeat('1', 64), 'M1', 'comp-token', null);
        $v2TokenBody['digest'] = $c202610->digest($v2TokenBody);
        try {
            $c202610->decode($c202610->canonicalize($v2TokenBody));
            self::fail('Expected 2026-10 to reject token in usage.fact.v2.');
        } catch (ProblemException $e) {
            self::assertSame(ProblemCode::ValidationInvalid, $e->problem);
        }

        // 2026-12 supports token in usage.fact.v2 (integers only, BC-ENV-45) and per_unit@2.
        $c202612 = Codec::forRevision('2026-12');
        self::assertContains('token', $c202612->supportedUnits());
        $v2TokenBody['digest'] = $c202612->digest($v2TokenBody);
        self::assertInstanceOf(UsageFactV2::class, $c202612->decode($c202612->canonicalize($v2TokenBody)));

        $fractional = $this->tokenFactV2Body(self::SELLER, self::SOURCE, 'f-tok-frac', 1, '12.5', 'sha256:'.str_repeat('2', 64), 'M1', 'comp-token', null);
        $fractional['digest'] = $c202612->digest($fractional);
        try {
            $c202612->decode($c202612->canonicalize($fractional));
            self::fail('Expected 2026-12 to reject fractional token quantity.');
        } catch (ProblemException $e) {
            self::assertSame(ProblemCode::ValidationInvalid, $e->problem);
        }

        $closedSupport = new FlexCrmBillingRouteSupport(new ConfigRepository(['tariffler' => ['billing_routes' => []]]));
        self::assertNull($closedSupport->qualify(new Ref('flexcrm', 'basis', 'M1'), 'ai.tokens', 'token', new Ref('flexcrm', 'price', 'token-v1')));
    }

    public function test_z10_e54_unqualified_token_rejected_before_b_with_200_remaining(): void
    {
        $closedRoute = new FlexCrmBillingRouteSupport(new ConfigRepository(['tariffler' => ['billing_routes' => []]]));
        $tApp = $this->bootTarifflerApp($closedRoute);
        $t = $this->setupTarifflerScenario($tApp, 'unqual', self::SELLER);

        $a = $this->reserveAndDispatch($tApp, $t, 'A', 'work-A', '800');
        $at = CommandJournal::now($this->workerDb());
        $settleA = $this->settle($tApp, $t, 'A', $a, $this->usageFact($t, $at, 'fact-A', '800', 'work-A', $a), 'settle-A');
        self::assertSame(CommandResultCode::Succeeded, $settleA->command->resultCode, $settleA->reason ?? '');
        self::assertSame(['800', '0', '0'], [$settleA->included, $settleA->billable, $settleA->unresolved]);

        // B requests 500 without qualified token route -> rejected before dispatch, 200 included remains free.
        $qB = $this->accessQuery($t['space'], 'B');
        $idB = $this->commandIdentity($t['space'], $qB, ReserveUsage::ACTION, 'work-B', ReserveUsage::input($qB, $t['meter'], '500'));
        $resB = $tApp->make(ReserveUsage::class)->reserve($idB, $qB, $t['meter'], '500');
        self::assertNotSame(CommandResultCode::Succeeded, $resB->command->resultCode);
        self::assertFalse($resB->dispatchAuthorized);

        self::assertSame(0, $this->workerDb()->table('entitlements.trf_outbox')->where('space_id', $t['space'])->count());
        self::assertSame('800', (string) $this->workerDb()->table('entitlements.trf_pool_balances')->where('space_id', $t['space'])->value('used'));
        self::assertSame('0', (string) $this->workerDb()->table('entitlements.trf_pool_balances')->where('space_id', $t['space'])->value('held'));
        self::assertSame('1000', (string) $this->workerDb()->table('entitlements.trf_grants')->where('space_id', $t['space'])->value('granted'));
        self::assertSame([], $tApp->make(VerifyProjections::class)->verify($t['space']));
    }

    public function test_z10_e54_full_chain_relay_g1_payer_switch_g2_credit_note_and_rollback(): void
    {
        $validUntil = (new DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+30 days')->format('Y-m-d\TH:i:s\Z');
        $route = new FlexCrmBillingRouteSupport(new ConfigRepository([
            'tariffler' => [
                'billing_routes' => [[
                    'selector' => [['flexcrm', 'basis', 'M1'], 'token', 'token', ['flexcrm', 'price', 'token-v1']],
                    'version' => 'v1',
                    'valid_until' => $validUntil,
                    'commercial_mapping' => [
                        'mappingRef' => 'mapping:M1-token-v1',
                        'priceRef' => ['namespace' => 'flexcrm', 'type' => 'price', 'external_id' => 'token-v1'],
                        'billingAccountRef' => ['namespace' => 'flexcrm', 'type' => 'payer', 'external_id' => 'M1'],
                    ],
                ]],
            ],
        ]));
        $seller = 'seller-q15b-'.bin2hex(random_bytes(4));
        $tApp = $this->bootTarifflerApp(new FlexCrmBillingRouteSupport(new ConfigRepository(['tariffler' => ['billing_routes' => []]])));
        $t = $this->setupTarifflerScenario($tApp, 'z10', $seller);
        $route = new FlexCrmBillingRouteSupport(new ConfigRepository([
            'tariffler' => [
                'billing_routes' => [[
                    'selector' => [['flexcrm', 'basis', 'M1'], $t['meter'], 'token', ['flexcrm', 'price', 'token-v1']],
                    'version' => 'v1',
                    'valid_until' => $validUntil,
                    'commercial_mapping' => [
                        'mappingRef' => 'mapping:M1-token-v1',
                        'priceRef' => ['namespace' => 'flexcrm', 'type' => 'price', 'external_id' => 'token-v1'],
                        'billingAccountRef' => ['namespace' => 'flexcrm', 'type' => 'payer', 'external_id' => 'M1'],
                    ],
                ]],
            ],
        ]));
        $tApp->instance(BillingRouteSupport::class, $route);
        $space = $t['space'];
        $windowId = $t['window'];
        $caller = new Caller($seller, 'test', self::INSTALLATION, 'worker', [self::SOURCE, 'G1', 'G2'], ['saas-billing']);

        // 1. Tariffler: A=800 (covered), B=500 (200 included + 300 billable on M1).
        $a = $this->reserveAndDispatch($tApp, $t, 'A', 'work-A', '800');
        $b = $this->reserveAndDispatch($tApp, $t, 'B', 'work-B', '500');
        $at = CommandJournal::now($this->workerDb());
        $resA = $this->settle($tApp, $t, 'A', $a, $this->usageFact($t, $at, 'fact-A', '800', 'work-A', $a), 'settle-A');
        self::assertSame(['800', '0', '0'], [$resA->included, $resA->billable, $resA->unresolved]);
        $resB1 = $this->settle($tApp, $t, 'B', $b, $this->usageFact($t, $at, 'fact-B', '500', 'work-B', $b, 1, null, '2'), 'settle-B');
        self::assertSame(['200', '300', '0'], [$resB1->included, $resB1->billable, $resB1->unresolved]);
        self::assertSame('300', $resB1->export_quantity);
        self::assertSame('M1', $resB1->payer?->externalId);

        $scope = new FeedScope($space, self::INSTALLATION, new Ref('flexcrm', 'seller', $seller), 'test', new Ref('flexcrm', 'source', self::SOURCE));

        // 2. Verify legacy outbox UPDATE denied (42501); poll rev1 via Flex Relay.
        $rApp = $this->bootRelayApp($space, $caller);
        $relay = $this->resolveRelay($rApp);
        $win1 = $relay->window($space, $windowId);
        $page1 = $relay->poll($win1, '0');
        self::assertCount(1, $page1);
        $line1 = $page1[0]['line'];
        self::assertInstanceOf(BillableLine::class, $line1);
        self::assertSame('300', $line1->quantity);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $line1->factId);
        self::assertSame('1', $line1->exportRevision);
        $this->assertSqlState('42501', function () use ($line1): void {
            $this->workerDb()->table('entitlements.trf_outbox')->where('id', $line1->outboxId)->update(['ack_receipt' => 'nope']);
        });

        // 3. Boot Billium Usage + Schedule + Rating + Ledger (real PG19).
        $bApp = $this->bootBilliumApp($caller);
        $codec = Codec::forRevision('2026-12');
        $metric = $this->registerMetric($bApp, $caller, 'ai.tokens', 'token', $codec, [self::SOURCE], false);
        $usage = $bApp->make(DatabaseUsage::class);

        $fact1Body = $this->tokenFactV2Body($seller, self::SOURCE, $line1->factId, 1, $line1->quantity, $metric->digest, 'M1', 'overage-token', null);
        $fact1Body['digest'] = $codec->digest($fact1Body);
        $fact1 = $codec->decode($codec->canonicalize($fact1Body));
        self::assertInstanceOf(UsageFactV2::class, $fact1);
        $rcpt1 = $usage->submitUsageFact($fact1);
        self::assertSame('accepted', $rcpt1->result);
        $relay->acknowledge($win1, $line1, $rcpt1->receiptRef);

        $this->attestEmptyInput($space, $windowId, 1);
        $sealG1 = (new SealWindow($this->streamStore(), new DatabaseDeliveryEvidence($this->streamStore(), $scope)))->seal($space, $windowId);
        self::assertNotNull($sealG1->manifest);
        self::assertSame(1, $sealG1->manifest->generation);

        $winG1 = $relay->window($space, $windowId);
        $closureG1 = $relay->closure($winG1);
        self::assertNotNull($closureG1);
        $obsG1 = $relay->observe($winG1, $closureG1, '1');
        $relay->checkpoint($winG1, $obsG1);
        self::assertTrue($relay->completed($winG1));

        // 4. Freeze g1 -> Rate (per_unit@2, 200 kop./1000, HALF_EVEN) -> Book (60 kop.) -> Issue INV-1 on M1.
        $aggService = $bApp->make(AggregationService::class);
        $winSelector = new WindowSelector($seller, 'test', 'ai.tokens', '1', $this->windowGroup('school-B', 'M1', 'overage-token'), (int) $this->startsAt->format('Uu'), (int) $this->endsAt->format('Uu'));
        $snap1 = $aggService->freeze(new FreezeAggregate($winSelector, null, 'freeze-z10-g1'))->body();
        self::assertSame('300.000000000', $snap1['quantity']);

        $price = $this->tokenPricePerUnit2($seller, 'token-v1', 1, '2');
        $bApp->make(PriceVersionStore::class)->publish($price, 'pub-token-v1');
        $occRef = $this->ensureOccurrence($bApp, $caller, 'sched-z10', 'overage-token', OccurrencePurpose::UsageSettlement);
        $prep1 = $bApp->make(RatingPreparer::class)->prepare(new PrepareRating(
            $occRef, 'M1', json_encode(['customerRef' => 'school-B'], JSON_THROW_ON_ERROR), '1',
            'sha256:'.hash('sha256', 'sched-z10'), 'sha256:'.hash('sha256', 'z10-src-1'),
            [['componentRef' => 'overage-token', 'snapshotRef' => $snap1['snapshotRef'], 'priceRef' => 'token-v1', 'priceVersion' => 1]],
        ));
        self::assertInstanceOf(PreparedRating::class, $prep1, json_encode($prep1, JSON_THROW_ON_ERROR));
        self::assertSame(['60', '0', '60'], [$prep1->draft->netMinor, $prep1->draft->taxMinor, $prep1->draft->grossMinor]);
        $book1 = $bApp->make(RatingBooking::class)->book(new BookRatedBasis($prep1, 'book-z10-g1'));
        self::assertNotNull($book1->obligationRef);

        $m1Scope = new BillingAccountScope($seller, 'test', 'M1');
        $inv1 = new CreateInvoice('01940000-0000-7000-8000-0000000015b1', $m1Scope, 'INV-1', 'school-B', [new InvoiceLineInput($book1->obligationRef)]);
        $bApp->make(Ledger::class)->createInvoice($inv1)->orThrow();
        $bApp->make(Ledger::class)->issueInvoice(new IssueInvoice('01940000-0000-7000-8000-0000000015b2', $m1Scope, 'INV-1'))->orThrow();
        self::assertSame('issued', $this->invoiceStatus($caller, 'INV-1'));
        self::assertSame(60, $this->invoiceTotalMinor($caller, 'INV-1'));
        self::assertSame(0, $this->accountObligationTotal($caller, 'M2'));

        // 5. Switch payer M1 -> M2 in Tariffler; verify DecideAccess returns M2.
        $this->switchPayerToM2($tApp, $t, $at->modify('-1 second'));
        self::assertSame('M1', $tApp->make(DecideAccess::class)->decide($this->accessQuery($space, 'B'))->payerRef?->externalId);
        $afterSwitch = new AccessQuery(new Ref('flexcrm', 'space', $space), new Ref('flexcrm', 'actor', 'q15b'), new Ref('flexcrm', 'beneficiary', 'B'), 'tokens', null, $at);
        self::assertSame('M2', $tApp->make(DecideAccess::class)->decide($afterSwitch)->payerRef?->externalId);

        // 6. Correct B: 500 -> 450 in Tariffler; produces rev2 (250 billable, same fact-B, still M1 / token-v1!).
        $factB2 = $this->usageFact($t, $at, 'fact-B', '450', 'work-B', $b, 2, $resB1->digest, '3');
        $resB2 = $this->correct($tApp, $t, 'B', $factB2, 'correct-B-450');
        self::assertSame(['200', '250', '0'], [$resB2->included, $resB2->billable, $resB2->unresolved]);
        self::assertSame('250', $resB2->export_quantity);
        self::assertSame('M1', $resB2->payer?->externalId);
        self::assertSame('fact-B', $resB2->factId);
        self::assertSame('token-v1', $resB2->commercialMapping['priceRef']['external_id']);
        self::assertSame('250', $this->capUsed($space, 'M1'));
        self::assertSame('0', $this->capUsed($space, 'M2'));

        $rApp = $this->bootRelayApp($space, $caller);
        $relay = $this->resolveRelay($rApp);
        $winOpen2 = $relay->window($space, $windowId);
        $page2 = $relay->poll($winOpen2, '1');
        self::assertCount(1, $page2);
        $line2 = $page2[0]['line'];
        self::assertInstanceOf(BillableLine::class, $line2);
        self::assertSame('250', $line2->quantity);
        self::assertSame($line1->factId, $line2->factId);
        self::assertSame('2', $line2->exportRevision);
        self::assertSame($line1->digest, json_decode($line2->payload, true, flags: JSON_THROW_ON_ERROR)['predecessor_digest']);

        // 7. Negative refusal (Q15b При отказе): unconfirmed observation MUST NOT advance checkpoint past g1.
        try {
            $relay->checkpoint($winOpen2, ['observation_id' => 99999999, 'generation' => 2, 'watermark' => '2']);
            self::fail('Expected unconfirmed observation checkpoint to be rejected.');
        } catch (LogicException) {
        }
        self::assertSame(1, $this->checkpointCount($caller, $space, $windowId));
        self::assertSame('1', $this->maxCheckpointWatermark($caller, $space, $windowId));

        // 8. Deliver rev2 (g2) TWICE: ingest, ack, seal g2 (priorDigest=g1.digest), observe & checkpoint; replay no-op.
        $bApp = $this->bootBilliumApp($caller);
        $fact2Body = $this->tokenFactV2Body($seller, self::SOURCE, $line2->factId, 2, $line2->quantity, $metric->digest, 'M1', 'overage-token', [
            'correctionRef' => 'tariffler:'.$line2->outboxId,
            'supersedesRevision' => 1,
            'originalFactDigest' => $fact1->digest,
        ]);
        $fact2Body['digest'] = $codec->digest($fact2Body);
        $fact2 = $codec->decode($codec->canonicalize($fact2Body));
        self::assertInstanceOf(UsageFactV2::class, $fact2);
        $rcpt2a = $bApp->make(DatabaseUsage::class)->submitUsageFact($fact2);
        $rcpt2b = $bApp->make(DatabaseUsage::class)->submitUsageFact($fact2);
        self::assertSame($rcpt2a->receiptRef, $rcpt2b->receiptRef);

        $rApp = $this->bootRelayApp($space, $caller);
        $relay = $this->resolveRelay($rApp);
        $relay->acknowledge($winOpen2, $line2, $rcpt2a->receiptRef);
        $relay->acknowledge($winOpen2, $line2, $rcpt2b->receiptRef);

        $this->attestEmptyInput($space, $windowId, 2);
        $sealG2 = (new SealWindow($this->streamStore(), new DatabaseDeliveryEvidence($this->streamStore(), $scope)))->seal($space, $windowId);
        self::assertNotNull($sealG2->manifest);
        self::assertSame(2, $sealG2->manifest->generation);
        self::assertSame($sealG1->manifest->digest, $sealG2->manifest->priorDigest);

        $winG2 = $relay->window($space, $windowId);
        $closureG2 = $relay->closure($winG2);
        self::assertNotNull($closureG2);
        $obsG2 = $relay->observe($winG2, $closureG2, '2');
        self::assertNotSame($obsG1['observation_id'], $obsG2['observation_id']);
        $relay->checkpoint($winG2, $obsG2);
        self::assertTrue($relay->completed($winG2));

        $handler = new RelayBillableFeedHandler($relay);
        self::assertTrue($handler->handle($space, $windowId));
        self::assertSame(2, $this->checkpointCount($caller, $space, $windowId));
        self::assertSame(2, $this->usageFactCount($caller, $line1->factId));

        // 9. Re-freeze g2 -> RatingCorrection::prepare/apply -> 60 -> 50, ONE credit note (-10) on M1, INV-1 unchanged, M2=0!
        $bApp = $this->bootBilliumApp($caller);
        $snap2 = $bApp->make(AggregationService::class)->freeze(new FreezeAggregate($winSelector, $snap1['snapshotDigest'], 'freeze-z10-g2'))->body();
        self::assertSame('250.000000000', $snap2['quantity']);
        self::assertSame(2, $snap2['snapshotRevision']);

        $this->publishZeroTaxCorrectionPolicy($bApp, 'zero-tax-corr', $this->endsAt);
        $correction = $bApp->make(RatingCorrection::class);
        $prepCorr = $correction->prepare(new PrepareCorrection(
            $seller, 'test', $occRef, CorrectionKind::LateUsage, null, 'tariffler_rev2_450', ReleasePolicy::OpenOnly, $this->endsAt,
        ));
        self::assertInstanceOf(PreparedCorrection::class, $prepCorr, json_encode($prepCorr, JSON_THROW_ON_ERROR));
        self::assertSame(['50', '0', '50'], [$prepCorr->computation->correctedBasis->netMinor, $prepCorr->computation->correctedBasis->taxMinor, $prepCorr->computation->correctedBasis->grossMinor]);
        self::assertSame(['-10', '0', '-10'], [$prepCorr->computation->deltaNetMinor, $prepCorr->computation->deltaTaxMinor, $prepCorr->computation->deltaGrossMinor]);

        $corrRcpt = $correction->apply(new ApplyCorrection($prepCorr, 'apply-z10-rev2'));
        self::assertSame('credit_note', $corrRcpt->outcome);
        $corrReplay = $correction->apply(new ApplyCorrection($prepCorr, 'apply-z10-rev2'));
        self::assertSame($corrRcpt->creditNoteRef, $corrReplay->creditNoteRef);

        self::assertSame(60, $this->invoiceTotalMinor($caller, 'INV-1'));
        self::assertSame(1, $this->invoiceCount($caller, 'M1'));
        self::assertSame(1, $this->creditNoteCount($caller, 'M1'));
        self::assertSame(10, $this->creditNoteTotalMinor($caller, 'M1'));
        self::assertSame(0, $this->accountObligationTotal($caller, 'M2'));
        self::assertSame(0, $this->creditNoteCount($caller, 'M2'));
        self::assertSame([], $tApp->make(VerifyProjections::class)->verify($space));

        // 10. Rollback check (Проверка возврата): both generations preserved, re-reading yields no 3rd document.
        $feedV2 = $rApp->make(\Tariffler\Quotas\Contracts\BillableFeedV2::class);
        $m1 = $feedV2->manifest($scope, $windowId, 1);
        $m2 = $feedV2->manifest($scope, $windowId, 2);
        self::assertNotNull($m1);
        self::assertNotNull($m2);
        self::assertSame($m1->digest, $m2->priorDigest);
        self::assertSame([], $relay->poll($winG2, '2'));
        self::assertSame(1, $this->invoiceCount($caller, 'M1'));
        self::assertSame(1, $this->creditNoteCount($caller, 'M1'));

        // 11. Independent Tariffler copies: B=500->150 (restores 50 included, 0 billable) and B=500->540 (40 unresolved).
        foreach ([['150', '150', '0', '0', '0'], ['540', '200', '300', '40', null]] as [$qty, $inc, $bil, $unres, $exp]) {
            $tApp = $this->bootTarifflerApp(new FlexCrmBillingRouteSupport(new ConfigRepository(['tariffler' => ['billing_routes' => []]])));
            $ti = $this->setupTarifflerScenario($tApp, 'copy-'.$qty, $seller);
            $tApp->instance(BillingRouteSupport::class, new FlexCrmBillingRouteSupport(new ConfigRepository([
                'tariffler' => [
                    'billing_routes' => [[
                        'selector' => [['flexcrm', 'basis', 'M1'], $ti['meter'], 'token', ['flexcrm', 'price', 'token-v1']],
                        'version' => 'v1',
                        'valid_until' => $validUntil,
                        'commercial_mapping' => [
                            'mappingRef' => 'mapping:M1-token-v1',
                            'priceRef' => ['namespace' => 'flexcrm', 'type' => 'price', 'external_id' => 'token-v1'],
                            'billingAccountRef' => ['namespace' => 'flexcrm', 'type' => 'payer', 'external_id' => 'M1'],
                        ],
                    ]],
                ],
            ])));
            $ai = $this->reserveAndDispatch($tApp, $ti, 'A', 'work-A', '800');
            $bi = $this->reserveAndDispatch($tApp, $ti, 'B', 'work-B', '500');
            $ati = CommandJournal::now($this->workerDb());
            $this->settle($tApp, $ti, 'A', $ai, $this->usageFact($ti, $ati, 'fact-A', '800', 'work-A', $ai), 'settle-A');
            $origI = $this->settle($tApp, $ti, 'B', $bi, $this->usageFact($ti, $ati, 'fact-B', '500', 'work-B', $bi, 1, null, '2'), 'settle-B');
            $corrI = $this->correct($tApp, $ti, 'B', $this->usageFact($ti, $ati, 'fact-B', $qty, 'work-B', $bi, 2, $origI->digest, '3'), 'corr-'.$qty);
            self::assertSame([$inc, $bil, $unres], [$corrI->included, $corrI->billable, $corrI->unresolved]);
            self::assertSame($exp, $corrI->export_quantity);
            if ($unres === '40') {
                $si = new FeedScope($ti['space'], self::INSTALLATION, new Ref('flexcrm', 'seller', $seller), 'test', new Ref('flexcrm', 'source', self::SOURCE));
                $seal = (new SealWindow($this->streamStore(), new DatabaseDeliveryEvidence($this->streamStore(), $si)))->seal($ti['space'], $ti['window']);
                self::assertNull($seal->manifest);
                self::assertSame('unresolved_allocation', $seal->reason);
            }
            self::assertSame([], $tApp->make(VerifyProjections::class)->verify($ti['space']));
        }
    }

    public function test_e53_half_even_rounding_and_zero_revision_without_duplicate(): void
    {
        $seller = 'seller-q15b-e53-'.bin2hex(random_bytes(4));
        $caller = new Caller($seller, 'test', self::INSTALLATION, 'worker', [self::SOURCE, 'G1', 'G2'], ['saas-billing']);
        $bApp = $this->bootBilliumApp($caller);
        $codec = Codec::forRevision('2026-12');
        $metric = $this->registerMetric($bApp, $caller, 'ai.tokens', 'token', $codec);
        $price = $this->tokenPricePerUnit2($seller, 'token-200', 1, '2');
        $bApp->make(PriceVersionStore::class)->publish($price, 'pub-token-200');
        $usage = $bApp->make(DatabaseUsage::class);
        $agg = $bApp->make(AggregationService::class);
        $preparer = $bApp->make(RatingPreparer::class);

        $rounded = [];
        foreach (['300', '250', '253'] as $idx => $qty) {
            $comp = 'tok-'.$qty;
            $body = $this->tokenFactV2Body($seller, self::SOURCE, 'f-'.$qty, 1, $qty, $metric->digest, 'M1', $comp, null);
            $body['digest'] = $codec->digest($body);
            $decoded = $codec->decode($codec->canonicalize($body));
            self::assertInstanceOf(UsageFactV2::class, $decoded);
            $usage->submitUsageFact($decoded);
            $snap = $agg->freeze(new FreezeAggregate(
                new WindowSelector($seller, 'test', 'ai.tokens', '1', $this->windowGroup('c1', 'M1', $comp), (int) $this->startsAt->format('Uu'), (int) $this->endsAt->format('Uu')),
                null,
                'frz-'.$qty,
            ))->body();
            $occ = $this->ensureOccurrence($bApp, $caller, 'sched-'.$qty, $comp, OccurrencePurpose::UsageSettlement);
            $prep = $preparer->prepare(new PrepareRating(
                $occ, 'M1', json_encode(['customerRef' => 'c1'], JSON_THROW_ON_ERROR), '1',
                'sha256:'.hash('sha256', 'sched-'.$qty), 'sha256:'.hash('sha256', 'src-'.$idx),
                [['componentRef' => $comp, 'snapshotRef' => $snap['snapshotRef'], 'priceRef' => 'token-200', 'priceVersion' => 1]],
            ));
            $status = $bApp->make(\Billium\Usage\Contracts\AggregationQueries::class)->windowStatus(new WindowSelector($seller, 'test', 'ai.tokens', '1', $this->windowGroup('c1', 'M1', $comp), (int) $this->startsAt->format('Uu'), (int) $this->endsAt->format('Uu')));
            self::assertInstanceOf(PreparedRating::class, $prep, json_encode([$prep, $status], JSON_THROW_ON_ERROR));
            $rounded[] = $prep->draft->netMinor;
        }
        self::assertSame(['60', '50', '51'], $rounded);
        self::assertSame('-10', bcsub($rounded[1], $rounded[0], 0));
        self::assertSame('12', IntegerRounding::divide('25', '2', 'half_even'));
        self::assertSame('14', IntegerRounding::divide('27', '2', 'half_even'));

        // E5.3/zero-revision: 300 -> 0 yields 1 credit note (-60), duplicate rev2 yields 0 new effects.
        $zComp = 'tok-zero';
        $z1Body = $this->tokenFactV2Body($seller, self::SOURCE, 'f-zero', 1, '300', $metric->digest, 'M1', $zComp, null);
        $z1Body['digest'] = $codec->digest($z1Body);
        $z1Fact = $codec->decode($codec->canonicalize($z1Body));
        self::assertInstanceOf(UsageFactV2::class, $z1Fact);
        $usage->submitUsageFact($z1Fact);
        $zSel = new WindowSelector($seller, 'test', 'ai.tokens', '1', $this->windowGroup('c1', 'M1', $zComp), (int) $this->startsAt->format('Uu'), (int) $this->endsAt->format('Uu'));
        $zSnap1 = $agg->freeze(new FreezeAggregate($zSel, null, 'frz-zero-1'))->body();
        $zOcc = $this->ensureOccurrence($bApp, $caller, 'sched-zero', $zComp, OccurrencePurpose::UsageSettlement);
        $zPrep1 = $preparer->prepare(new PrepareRating(
            $zOcc, 'M1', json_encode(['customerRef' => 'c1'], JSON_THROW_ON_ERROR), '1',
            'sha256:'.hash('sha256', 'sched-zero'), 'sha256:'.hash('sha256', 'z-src-1'),
            [['componentRef' => $zComp, 'snapshotRef' => $zSnap1['snapshotRef'], 'priceRef' => 'token-200', 'priceVersion' => 1]],
        ));
        self::assertInstanceOf(PreparedRating::class, $zPrep1);
        self::assertSame('60', $zPrep1->draft->grossMinor);
        $zBook1 = $bApp->make(RatingBooking::class)->book(new BookRatedBasis($zPrep1, 'book-zero-1'));
        $m1Scope = new BillingAccountScope($seller, 'test', 'M1');
        $bApp->make(Ledger::class)->createInvoice(new CreateInvoice('01940000-0000-7000-8000-0000000015b3', $m1Scope, 'INV-ZERO', 'c1', [new InvoiceLineInput($zBook1->obligationRef)]))->orThrow();
        $bApp->make(Ledger::class)->issueInvoice(new IssueInvoice('01940000-0000-7000-8000-0000000015b4', $m1Scope, 'INV-ZERO'))->orThrow();

        $z2Body = $this->tokenFactV2Body($seller, self::SOURCE, 'f-zero', 2, '0', $metric->digest, 'M1', $zComp, [
            'correctionRef' => 'zero-corr-1', 'supersedesRevision' => 1, 'originalFactDigest' => $z1Fact->digest,
        ]);
        $z2Body['digest'] = $codec->digest($z2Body);
        $z2Fact = $codec->decode($codec->canonicalize($z2Body));
        self::assertInstanceOf(UsageFactV2::class, $z2Fact);
        $usage->submitUsageFact($z2Fact);
        $usage->submitUsageFact($z2Fact);
        $zSnap2 = $agg->freeze(new FreezeAggregate($zSel, $zSnap1['snapshotDigest'], 'frz-zero-2'))->body();
        self::assertSame('0.000000000', $zSnap2['quantity']);

        $this->publishZeroTaxCorrectionPolicy($bApp, 'zero-tax-z', $this->endsAt);
        $corrService = $bApp->make(RatingCorrection::class);
        $zPrep2 = $corrService->prepare(new PrepareCorrection($seller, 'test', $zOcc, CorrectionKind::LateUsage, null, 'zero_revision', ReleasePolicy::OpenOnly, $this->endsAt));
        self::assertInstanceOf(PreparedCorrection::class, $zPrep2, json_encode($zPrep2, JSON_THROW_ON_ERROR));
        self::assertSame(['0', '0', '0'], [$zPrep2->computation->correctedBasis->netMinor, $zPrep2->computation->correctedBasis->taxMinor, $zPrep2->computation->correctedBasis->grossMinor]);
        self::assertSame(['-60', '0', '-60'], [$zPrep2->computation->deltaNetMinor, $zPrep2->computation->deltaTaxMinor, $zPrep2->computation->deltaGrossMinor]);
        $zRcpt1 = $corrService->apply(new ApplyCorrection($zPrep2, 'apply-zero-rev2'));
        $zRcpt2 = $corrService->apply(new ApplyCorrection($zPrep2, 'apply-zero-rev2'));
        self::assertSame('credit_note', $zRcpt1->outcome);
        self::assertSame($zRcpt1->creditNoteRef, $zRcpt2->creditNoteRef);
        self::assertSame(1, $this->creditNoteCount($caller, 'M1'));
        self::assertSame(60, $this->creditNoteTotalMinor($caller, 'M1'));
    }

    public function test_e52_positive_money_two_bases_and_incomplete_groups(): void
    {
        $seller = 'seller-q15b-e52-'.bin2hex(random_bytes(4));
        $caller = new Caller($seller, 'test', self::INSTALLATION, 'worker', [self::SOURCE, 'G1', 'G2'], ['saas-billing']);
        $bApp = $this->bootBilliumApp($caller);
        $codec = Codec::forRevision('2026-12');
        $secMetric = $this->registerMetric($bApp, $caller, 'lesson.seconds', 'second', $codec);
        $usage = $bApp->make(DatabaseUsage::class);

        $secBody = $this->tokenFactV2Body($seller, self::SOURCE, 'f-sec-1', 1, '2700', $secMetric->digest, 'M1', 'comp-seconds', null, 'lesson.seconds', 'second');
        $secBody['digest'] = $codec->digest($secBody);
        $secFact = $codec->decode($codec->canonicalize($secBody));
        self::assertInstanceOf(UsageFactV2::class, $secFact);
        $usage->submitUsageFact($secFact);
        $secSnap = $bApp->make(AggregationService::class)->freeze(new FreezeAggregate(
            new WindowSelector($seller, 'test', 'lesson.seconds', '1', $this->windowGroup('c1', 'M1', 'comp-seconds'), (int) $this->startsAt->format('Uu'), (int) $this->endsAt->format('Uu')),
            null,
            'frz-sec-1',
        ))->body();

        $secPrice = $this->priceVersion($seller, 'sec-2kop', 1, StrategyId::PerUnit, 1, 'second', new PerUnitTerms('0.02'));
        $fixPrice = $this->priceVersion($seller, 'fix-700', 1, StrategyId::Fixed, 1, 'event', new FixedTerms('7.00', 'per_component_occurrence'));
        $prices = $bApp->make(PriceVersionStore::class);
        $prices->publish($secPrice, 'pub-sec-2kop');
        $prices->publish($fixPrice, 'pub-fix-700');

        $occSec = $this->ensureOccurrence($bApp, $caller, 'sched-sec', 'comp-seconds', OccurrencePurpose::UsageSettlement);
        $occFix = $this->ensureOccurrence($bApp, $caller, 'sched-fix', 'comp-fixed', OccurrencePurpose::RecurringCharge);
        $preparer = $bApp->make(RatingPreparer::class);
        $booking = $bApp->make(RatingBooking::class);

        $pSec = $preparer->prepare(new PrepareRating($occSec, 'M1', json_encode(['customerRef' => 'c1'], JSON_THROW_ON_ERROR), '1',
            'sha256:'.hash('sha256', 'sched-sec'), 'sha256:'.hash('sha256', 'sec-src'),
            [['componentRef' => 'comp-seconds', 'snapshotRef' => $secSnap['snapshotRef'], 'priceRef' => 'sec-2kop', 'priceVersion' => 1]]));
        $pFix = $preparer->prepare(new PrepareRating($occFix, 'M1', json_encode(['customerRef' => 'c1'], JSON_THROW_ON_ERROR), '1',
            'sha256:'.hash('sha256', 'sched-fix'), 'sha256:'.hash('sha256', 'fix-src'),
            [['componentRef' => 'comp-fixed', 'snapshotRef' => 'fixed', 'priceRef' => 'fix-700', 'priceVersion' => 1]]));
        self::assertInstanceOf(PreparedRating::class, $pSec, json_encode($pSec, JSON_THROW_ON_ERROR));
        self::assertInstanceOf(PreparedRating::class, $pFix, json_encode($pFix, JSON_THROW_ON_ERROR));
        self::assertSame('5400', $pSec->draft->grossMinor);
        self::assertSame('700', $pFix->draft->grossMinor);

        $bSec = $booking->book(new BookRatedBasis($pSec, 'book-sec-1'));
        $bFix = $booking->book(new BookRatedBasis($pFix, 'book-fix-1'));
        self::assertSame($bSec->obligationRef, $booking->book(new BookRatedBasis($pSec, 'book-sec-1'))->obligationRef);
        self::assertSame($bFix->obligationRef, $booking->book(new BookRatedBasis($pFix, 'book-fix-1'))->obligationRef);
        self::assertSame(6100, $this->accountObligationTotal($caller, 'M1'));
        self::assertSame(2, $this->accountObligationCount($caller, 'M1'));

        // E5.2/incomplete-groups: missing required source G2 holds freeze.
        $this->registerMetric($bApp, $caller, 'lesson.incomplete', 'second', $codec, ['G1', 'G2']);
        $g1Payload = [
            'sourceRef' => 'G1', 'evidenceSeq' => 1, 'status' => CompletenessStatus::Complete->value,
            'rangeStartMicros' => (int) $this->startsAt->format('Uu'), 'rangeEndMicros' => (int) $this->endsAt->format('Uu'),
            'watermarkMicros' => (int) $this->endsAt->format('Uu') + 300_000_000, 'repairOrReplayRef' => null,
        ];
        $evidence = new SourceCompleteness('G1', 1, CompletenessStatus::Complete, $g1Payload['rangeStartMicros'], $g1Payload['rangeEndMicros'], $g1Payload['watermarkMicros'], null, $codec->digest($g1Payload));
        $bApp->make(SourceCompletenessIntake::class)->record(new RecordSourceCompleteness($seller, 'test', $evidence));
        try {
            $bApp->make(AggregationService::class)->freeze(new FreezeAggregate(
                new WindowSelector($seller, 'test', 'lesson.incomplete', '1', $this->windowGroup('c1', 'M1', 'comp-inc'), (int) $this->startsAt->format('Uu'), (int) $this->endsAt->format('Uu')),
                null,
                'frz-inc',
            ));
            self::fail('Expected freeze to be held when required source G2 is missing.');
        } catch (ProblemException $e) {
            self::assertSame(ProblemCode::UsageConflict, $e->problem);
        }
    }

    private function bootTarifflerApp(BillingRouteSupport $route): Application
    {
        $dbName = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $app = new Application(dirname(__DIR__, 5).'/apps/central');
        $config = new ConfigRepository([
            'packman' => ['schema' => ['auto_load_migrations' => false]],
            'tariffler' => [
                'connection' => 'control_plane',
                'schema' => 'entitlements',
                'auto_load_migrations' => false,
                'authority' => ['verifier' => self::class],
            ],
            'database' => [
                'default' => 'control_plane',
                'connections' => [
                    'control_plane' => ['driver' => 'pgsql', 'database' => $dbName, 'username' => 'cp_worker', 'prefix' => ''],
                ],
            ],
        ]);
        $dbManager = $this->dbManager();
        $app->instance('config', $config);
        $app->instance(ConfigContract::class, $config);
        $app->instance('db', $dbManager);
        $app->instance(DatabaseManager::class, $dbManager);
        $app->instance(AuthorityVerifier::class, $this->tarifflerVerifier());
        $app->instance(BillingRouteSupport::class, $route);
        $app->register(\Packman\Plugins\Laravel\PluginsServiceProvider::class);
        $app->register(TarifflerServiceProvider::class);
        $app->register(QuotasServiceProvider::class);
        $app->boot();

        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Config::swap($config);
        DB::swap($dbManager);

        return $app;
    }

    /** @return array{space: string, meter: string, pool: string, plan_version: string, window: string, seller: string} */
    private function setupTarifflerScenario(Application $tApp, string $suffix, string $seller): array
    {
        $space = (string) Str::uuid();
        $this->ownerDb()->table('entitlements.trf_spaces')->insert([
            'id' => $space, 'seller_namespace' => 'flexcrm', 'seller_type' => 'seller',
            'seller_external_id' => $seller, 'environment' => 'test', 'namespace' => 'flexcrm',
            'space_key' => 'q15b-'.$suffix.'-'.bin2hex(random_bytes(4)),
        ]);

        $plan = (string) Str::uuid();
        $feature = (string) Str::uuid();
        $this->ownerDb()->table('entitlements.trf_plans')->insert([
            'space_id' => $space, 'id' => $plan, 'plan_key' => 'school', 'family_key' => 'test', 'title' => 'Tokens',
        ]);
        $this->ownerDb()->table('entitlements.trf_features')->insert([
            'space_id' => $space, 'id' => $feature, 'feature_key' => 'tokens', 'definition_version' => 1,
            'kind' => 'metered', 'requires_context' => false, 'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => '1', 'config_schema_ref' => (new Ref('flexcrm', 'schema', 'builtin'))->key(), 'config_schema_version' => '1',
        ]);
        $draft = $tApp->make(CatalogStore::class)->createDraft($space, $plan, 1, terms: [
            'tokens' => ['featureId' => $feature, 'ruleState' => RuleState::Unlimited, 'overridePolicy' => OverridePolicy::Forbidden],
        ]);
        $publisher = $tApp->make(PublishPlanVersion::class);
        $published = $publisher->publish($space, $draft, 2, 'publish',
            $this->adminProof($space, PublishPlanVersion::ACTION, $draft, 'publish', $publisher->input($space, $draft), 2));
        self::assertNull($published->rejection);

        $meterId = (string) Str::uuid();
        $this->ownerDb()->table('entitlements.trf_meters')->insert([
            'space_id' => $space, 'id' => $meterId, 'meter_key' => 'token', 'version' => 'v1', 'unit' => 'token',
            'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}', 'handler_id' => 'tokens',
            'handler_version' => 'v1', 'digest' => str_repeat('a', 64),
        ]);

        $owner = new Ref('flexcrm', 'owner', 'M1');
        $funding = $tApp->make(ConfigureFunding::class);
        $poolArgs = [$owner, $meterId, PoolMode::FiniteGrants, $this->calendar];
        $poolRcpt = $funding->registerPool($this->adminProof($space, ConfigureFunding::REGISTER_POOL, 'pool-M1', 'pool-M1', ConfigureFunding::poolInput(...$poolArgs)), ...$poolArgs);
        self::assertSame(CommandResultCode::Succeeded, $poolRcpt->resultCode);
        $poolId = (string) $poolRcpt->resultRef;

        $grantArgs = ['initial', $owner, '1', '1000', $this->startsAt, null, new Ref('flexcrm', 'evidence', 'grant')];
        $grantRcpt = $tApp->make(GrantLedger::class)->issueGrant($this->adminProof($space, GrantLedger::ISSUE_GRANT, $poolId, 'grant-M1', GrantLedger::issueInput(...$grantArgs)), ...$grantArgs);
        self::assertSame(CommandResultCode::Succeeded, $grantRcpt->resultCode);

        $basis = new Ref('flexcrm', 'basis', 'M1');
        $payer = new Ref('flexcrm', 'payer', 'M1');
        $evidence = new Ref('flexcrm', 'evidence', 'agreement');
        $assign = $tApp->make(AssignPlan::class);
        foreach (['A', 'B'] as $school) {
            $subject = new Ref('flexcrm', 'beneficiary', $school);
            $key = 'assign-'.$school;
            $input = AssignPlan::input($draft, $subject, $this->startsAt, null, $evidence, slot: $school,
                fundingMode: FundingMode::Direct, includedBasis: $basis, overageBasis: $basis, payer: $payer);
            $assigned = $assign->assign($space, $school, $draft, $subject, $this->startsAt, null, 0, $key,
                $this->adminProof($space, AssignPlan::ACTION, $school, $key, $input), $evidence,
                slot: $school, fundingMode: FundingMode::Direct, includedBasis: $basis, overageBasis: $basis, payer: $payer);
            self::assertNull($assigned->rejection);

            $bindArgs = [$assigned->resultRef, $basis, 'direct', $subject, $meterId, $poolId, $this->startsAt, null, $school, '1000', $this->calendar];
            $bKey = 'bind-'.$school;
            $bound = $funding->bindPool($this->adminProof($space, ConfigureFunding::BIND_POOL, $bKey, $bKey, ConfigureFunding::bindingInput(...$bindArgs)), 0, ...$bindArgs);
            self::assertSame(CommandResultCode::Succeeded, $bound->resultCode);
            $this->seedHead($space, 'subject', $subject->key());
        }
        $this->seedHead($space, 'subject', (new Ref('flexcrm', 'actor', 'q15b'))->key());
        $this->seedHead($space, 'stream', AuthorityHeads::STREAM_SCOPE_KEY);

        $consentArgs = ['bucket', $basis, $payer, $payer, new Ref('flexcrm', 'agreement', 'M1'), '1', new Ref('flexcrm', 'component', 'overage'),
            $meterId, 'token', '300', $this->calendar, 'postpaid', $evidence, str_repeat('b', 64), $this->startsAt, null,
            new Ref('flexcrm', 'price', 'token-v1'), 'v1'];
        $consent = $funding->setConsent($this->adminProof($space, ConfigureFunding::SET_CONSENT, 'M1', 'consent', ConfigureFunding::consentInput(...$consentArgs)), 0, ...$consentArgs);
        self::assertSame(CommandResultCode::Succeeded, $consent->resultCode);

        $windowId = (string) Str::uuid();
        $tApp->make(RecordSourceInput::class)->registerWindow(
            $space, $windowId, 'M1', '2026-10', $this->startsAt, $this->endsAt,
            [$basis], ['worker/2026-10' => new Ref('flexcrm', 'source', 'worker')], new Ref('flexcrm', 'seller', $seller), 'test', new Ref('flexcrm', 'source', self::SOURCE),
        );

        return ['space' => $space, 'meter' => $meterId, 'pool' => $poolId, 'plan_version' => $draft, 'window' => $windowId, 'seller' => $seller];
    }

    /** @param array{space: string, meter: string, pool: string, plan_version: string, window: string, seller: string} $t */
    private function switchPayerToM2(Application $tApp, array $t, DateTimeImmutable $at): void
    {
        $space = $t['space'];
        $basis = new Ref('flexcrm', 'basis', 'M2');
        $payer = new Ref('flexcrm', 'payer', 'M2');
        $evidence = new Ref('flexcrm', 'evidence', 'M2-agreement');
        $args = ['M2-bucket', $basis, $payer, $payer, new Ref('flexcrm', 'agreement', 'M2'), '1', new Ref('flexcrm', 'component', 'overage'),
            $t['meter'], 'token', '900', $this->calendar, 'postpaid', $evidence, str_repeat('c', 64), $at, null,
            new Ref('flexcrm', 'price', 'token-v2'), 'v2'];
        $consent = $tApp->make(ConfigureFunding::class)->setConsent(
            $this->adminProof($space, ConfigureFunding::SET_CONSENT, 'M2', 'consent-M2', ConfigureFunding::consentInput(...$args)), 0, ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $consent->resultCode);
        $subject = new Ref('flexcrm', 'beneficiary', 'B');
        $included = new Ref('flexcrm', 'basis', 'M1');
        $input = AssignPlan::input($t['plan_version'], $subject, $at, null, $evidence, slot: 'B',
            fundingMode: FundingMode::Direct, includedBasis: $included, overageBasis: $basis, payer: $payer);
        $res = $tApp->make(AssignPlan::class)->assign(
            $space, 'B', $t['plan_version'], $subject, $at, null, 1, 'reassign-B',
            $this->adminProof($space, AssignPlan::ACTION, 'B', 'reassign-B', $input, 1), $evidence,
            slot: 'B', fundingMode: FundingMode::Direct, includedBasis: $included, overageBasis: $basis, payer: $payer,
        );
        self::assertNull($res->rejection);
    }

    /** @param array{space: string, meter: string, pool: string, plan_version: string, window: string, seller: string} $t */
    private function reserveAndDispatch(Application $tApp, array $t, string $school, string $work, string $max): ReservationReceipt
    {
        $q = $this->accessQuery($t['space'], $school);
        $id = $this->commandIdentity($t['space'], $q, ReserveUsage::ACTION, $work, ReserveUsage::input($q, $t['meter'], $max));
        $held = $tApp->make(ReserveUsage::class)->reserve($id, $q, $t['meter'], $max);
        self::assertSame(CommandResultCode::Succeeded, $held->command->resultCode, json_encode([$held->reason, $held->command->resultBody], JSON_THROW_ON_ERROR));
        $sendId = $this->commandIdentity($t['space'], $q, DispatchReservation::AUTHORIZE, 'send-'.$work, DispatchReservation::input($q, $held->reservationId, $held->stateVersion, $held->fence, 'attempt-'.$work));
        $authorized = $tApp->make(DispatchReservation::class)->authorizeDispatch($sendId, $q, $held->reservationId, $held->stateVersion, $held->fence, 'attempt-'.$work);
        self::assertTrue($authorized->dispatchAuthorized, $authorized->reason ?? '');

        return $authorized;
    }

    /** @param array{space: string, meter: string, pool: string, plan_version: string, window: string, seller: string} $t */
    private function settle(Application $tApp, array $t, string $school, ReservationReceipt $hold, UsageFact $fact, string $key): AllocationResult
    {
        $q = $this->accessQuery($t['space'], $school);
        $id = $this->commandIdentity($t['space'], $q, SettleUsage::SETTLE, $key, SettleUsage::settleInput($q, $hold->reservationId, $fact));

        return $tApp->make(SettleUsage::class)->settle($id, $q, $hold->reservationId, $fact);
    }

    /** @param array{space: string, meter: string, pool: string, plan_version: string, window: string, seller: string} $t */
    private function correct(Application $tApp, array $t, string $school, UsageFact $fact, string $key): AllocationResult
    {
        $q = $this->accessQuery($t['space'], $school);
        $reason = new Ref('flexcrm', 'reason', 'supplier-replacement');
        $id = $this->commandIdentity($t['space'], $q, CorrectUsage::ACTION, $key, CorrectUsage::input($q, $fact, $reason));

        return $tApp->make(CorrectUsage::class)->correct($id, $q, $fact, $reason);
    }

    /** @param array{space: string, meter: string, pool: string, plan_version: string, window: string, seller: string} $t */
    private function usageFact(array $t, DateTimeImmutable $at, string $id, string $qty, string $work, ReservationReceipt $hold, int $rev = 1, ?string $pred = null, string $seq = '1'): UsageFact
    {
        $pos = new \Tariffler\Quotas\Data\SourcePosition($t['window'], 'worker/2026-10', $seq, hash('sha256', $t['window'].':'.$id.':r'.$rev.':'.$seq));
        return new UsageFact(new Ref('flexcrm', 'source', 'worker'), $id, $hold->attempt, $t['meter'], 'token', $qty, $at, $at->modify('+1 millisecond'), new Ref('flexcrm', 'evidence', 'provider-final'), ['tokens' => $qty], $work, $rev, $pred, $hold->snapshotId, true, [$pos]);
    }

    private function accessQuery(string $space, string $school): AccessQuery
    {
        return new AccessQuery(
            new Ref('flexcrm', 'space', $space),
            new Ref('flexcrm', 'actor', 'q15b'),
            new Ref('flexcrm', 'beneficiary', $school),
            'tokens',
            null,
            $this->startsAt,
        );
    }

    private function tarifflerVerifier(): AuthorityVerifier
    {
        $digest = &$this->lastCommandDigest;
        return new class($this->workerDb(), $digest) implements AuthorityVerifier {
            public function __construct(private readonly PostgresConnection $db, private string &$digest) {}
            public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
            {
                $checkedAt = CommandJournal::now($this->db)->modify('-1 second');
                $validUntil = $checkedAt->modify('+1 hour');
                return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, [
                    new AuthorityEvidence(new Ref('flexcrm', 'authority', 'identity'), new Ref('flexcrm', 'stream', 'schools'), $query->actor, 1, 1, $checkedAt, $validUntil, $action, \Tariffler\Core\Enums\EvidenceOutcome::Allow, $this->digest),
                ]);
            }
        };
    }

    private function seedHead(string $space, string $kind, string $key): void
    {
        $this->ownerDb()->table('entitlements.trf_authority_heads')->insertOrIgnore([
            'space_id' => $space, 'authority_ref' => (new Ref('flexcrm', 'authority', 'identity'))->key(),
            'stream_scope_ref' => (new Ref('flexcrm', 'stream', 'schools'))->key(), 'head_kind' => $kind, 'scope_key' => $key,
            'epoch' => 1, 'observed_through' => 1, 'proof_policy_version' => '1', 'blocked' => false, 'stream_gap' => false,
        ]);
    }

    /** @param array<string, mixed> $input */
    private function adminProof(string $space, string $action, string $resource, string $key, array $input, int $revision = 0): AdminProof
    {
        $actor = new Ref('flexcrm', 'actor', 'admin');
        $source = new Ref('flexcrm', 'source', 'admin');
        $digest = AdminProof::digest($actor, $source, $space, $action, $resource, $key, $revision, $input);

        return new AdminProof($actor, $source, $space, $action, $resource, $key, $digest, (new DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+30 days'));
    }

    /** @param array<string, mixed> $input */
    private function commandIdentity(string $space, AccessQuery $query, string $action, string $key, array $input): CommandIdentity
    {
        $identity = CommandIdentity::fromPayload(new Ref('flexcrm', 'space', $space), new Ref('flexcrm', 'source', 'worker'), $action, $key, $input);
        $this->lastCommandDigest = $identity->inputDigest;

        return $identity;
    }

    /** @return array<string, string> */
    private function windowGroup(string $customer, string $account, string $component): array
    {
        return [
            'subjectRef' => 'B',
            'customerRef' => $customer,
            'billingAccountRef' => $account,
            'componentRef' => $component,
            'agreementRef' => 'agr-M1',
            'agreementRevision' => '1',
            'attributionVersion' => 'host_snapshot/1',
            'mappingRef' => 'mapping:M1-token-v1',
            'periodRef' => '2026-10',
        ];
    }

    /** @param array<string, mixed>|null $correction
     *  @return array<string, mixed>
     */
    private function tokenFactV2Body(string $seller, string $source, string $factId, int $revision, string $qty, string $metricDigest, string $account, string $component, ?array $correction, string $metricRef = 'ai.tokens', string $unit = 'token'): array
    {
        $body = [
            'schema' => 'usage.fact.v2',
            'sellerRef' => $seller,
            'source' => $source,
            'factId' => $factId,
            'revision' => $revision,
            'metricRef' => $metricRef,
            'metricVersion' => '1',
            'metricDigest' => $metricDigest,
            'unit' => $unit,
            'attribution' => [
                'customerRef' => $component === 'overage-token' ? 'school-B' : 'c1',
                'billingAccountRef' => $account,
                'subjectRef' => 'B',
                'componentRef' => $component,
                'agreementRef' => 'agr-M1',
                'agreementRevision' => 1,
                'attributionVersion' => 'host_snapshot/1',
                'effectiveAt' => $this->startsAt->format('Y-m-d\TH:i:s\Z'),
            ],
            'interval' => ['start' => $this->startsAt->format('Y-m-d\TH:i:s\Z'), 'end' => $this->endsAt->format('Y-m-d\TH:i:s\Z')],
            'eventAt' => $this->startsAt->modify('+1 minute')->format('Y-m-d\TH:i:s\Z'),
            'receivedAt' => $this->startsAt->modify('+2 minutes')->format('Y-m-d\TH:i:s\Z'),
            'value' => ['kind' => 'decimal', 'quantity' => $qty],
            'grouping' => [],
            'billableStream' => [
                'mode' => 'normalized_net_billable',
                'policy' => 'exclusive_commercial_basis/1',
                'commercialBasisRef' => 'M1',
                'normalizationRef' => 'mapping:M1-token-v1',
            ],
            'provenance' => [
                'collector' => 'tariffler-billable-feed',
                'version' => '1',
                'sourceRef' => 'q15b:'.$factId.':r'.$revision,
                'sourceDigest' => 'sha256:'.hash('sha256', $factId.':'.$revision.':'.$qty),
            ],
        ];
        if ($correction !== null) {
            $body['correction'] = $correction;
        }

        return $body;
    }

    /** @param list<string> $requiredSources */
    private function registerMetric(Application $bApp, Caller $caller, string $metricRef, string $unit, Codec $codec, array $requiredSources = [self::SOURCE], bool $seedCompleteness = true): MetricVersion
    {
        $body = [
            'schema' => 'usage.metric.v1', 'sellerRef' => $caller->sellerRef, 'metricRef' => $metricRef,
            'metricVersion' => '1', 'unit' => $unit, 'quantityPrecision' => 'decimal_24_9/1',
            'sourceSelection' => ['sources' => $requiredSources, 'filters' => []],
            'model' => ['id' => 'additive_sum', 'version' => 1], 'extraction' => ['kind' => 'decimal_field', 'field' => 'quantity'],
            'groupingDimensions' => [], 'attributionPolicy' => ['id' => 'immutable_host_snapshot', 'version' => 1],
            'effectiveCutoffPolicy' => ['id' => 'event_at', 'version' => 1],
            'correctionPolicy' => ['id' => 'replace_same_fact_revision', 'version' => 1],
            'latePolicy' => ['id' => 'original_period_adjustment', 'version' => 1],
            'finalityPolicy' => ['id' => 'source_watermark', 'version' => 1],
            'billableStream' => ['mode' => 'normalized_net_billable', 'policy' => 'exclusive_commercial_basis/1',
                'commercialBasisRef' => 'M1', 'normalizationRef' => 'mapping:M1-token-v1'],
        ];
        $body['digest'] = $codec->digest($body);
        $metric = $codec->decode($codec->canonicalize($body));
        self::assertInstanceOf(MetricVersion::class, $metric);
        $bApp->make(DatabaseUsage::class)->registerMetric($metric);

        $contractRef = 'finality-'.$metricRef;
        $lateGrace = $seedCompleteness ? 300_000_000 : 0;
        $contractPayload = [
            'contractRef' => $contractRef, 'version' => 1, 'requiredSources' => $requiredSources,
            'lateGraceMicros' => $lateGrace, 'postFinalPolicy' => 'accept_adjust', 'reopenAllowed' => true,
        ];
        $this->ownerDb()->table('billing.billium_usage_source_finality_contract')->insert([
            'seller_ref' => $caller->sellerRef, 'environment' => 'test', 'contract_ref' => $contractRef, 'version' => 1,
            'required_sources' => json_encode($requiredSources, JSON_THROW_ON_ERROR), 'late_grace_micros' => $lateGrace,
            'post_final_policy' => 'accept_adjust', 'reopen_allowed' => true,
            'contract_digest' => \Billium\Usage\Internal\Canonical\CanonicalJson::digest($contractPayload),
        ]);
        $this->ownerDb()->table('billing.billium_usage_aggregation_policy')->insert([
            'seller_ref' => $caller->sellerRef, 'environment' => 'test', 'metric_ref' => $metricRef,
            'metric_version' => 1, 'metric_definition_digest' => $metric->digest,
            'semantics' => 'additive', 'algorithm_id' => 'additive_sum', 'algorithm_version' => 1,
            'gauge_policy' => null, 'missing_initial' => 'refuse', 'carry_forward' => false,
            'quantity_scale' => 9, 'rounding_mode' => 'half_even', 'allow_negative' => false,
            'finality_contract_ref' => $contractRef, 'finality_contract_version' => 1,
            'identity_key_version' => null, 'identity_namespace' => null, 'cross_source_identity_policy' => 'shared',
        ]);

        if ($seedCompleteness && $requiredSources === [self::SOURCE]) {
            $payload = [
                'sourceRef' => self::SOURCE, 'evidenceSeq' => 1, 'status' => CompletenessStatus::Complete->value,
                'rangeStartMicros' => (int) $this->startsAt->format('Uu'), 'rangeEndMicros' => (int) $this->endsAt->format('Uu'),
                'watermarkMicros' => (int) $this->endsAt->format('Uu') + 300_000_000, 'repairOrReplayRef' => null,
            ];
            $evidence = new SourceCompleteness(self::SOURCE, 1, CompletenessStatus::Complete, $payload['rangeStartMicros'],
                $payload['rangeEndMicros'], $payload['watermarkMicros'], null, $codec->digest($payload));
            $bApp->make(SourceCompletenessIntake::class)->record(new RecordSourceCompleteness($caller->sellerRef, 'test', $evidence));
        }

        return $metric;
    }

    private function tokenPricePerUnit2(string $seller, string $priceRef, int $version, string $unitPrice): PriceVersion
    {
        $rules = new QuantityRules(9, '1', '1000', '1', IncrementMode::None);
        $draft = new PriceVersion($seller, $priceRef, $version, StrategyId::PerUnit, 2, 'RUB', 2, 'ISO4217-2026-10', 'token', $rules, new PerUnitTerms($unitPrice), RoundingMode::HalfEven, RoundingStage::AfterTax, 'q15b-half-even/1', null, 'draft');

        return new PriceVersion($seller, $priceRef, $version, StrategyId::PerUnit, 2, 'RUB', 2, 'ISO4217-2026-10', 'token', $rules, new PerUnitTerms($unitPrice), RoundingMode::HalfEven, RoundingStage::AfterTax, 'q15b-half-even/1', null, RatingCanonicalJson::termsDigest($draft));
    }

    private function priceVersion(string $seller, string $priceRef, int $version, StrategyId $strategy, int $strategyVersion, string $unit, object $terms): PriceVersion
    {
        $rules = new QuantityRules(9, '1', '1', '1', IncrementMode::None);
        $draft = new PriceVersion($seller, $priceRef, $version, $strategy, $strategyVersion, 'RUB', 2, 'ISO4217-2026-10', $unit, $rules, $terms, RoundingMode::HalfEven, RoundingStage::AfterTax, 'q15b-half-even/1', null, 'draft');

        return new PriceVersion($seller, $priceRef, $version, $strategy, $strategyVersion, 'RUB', 2, 'ISO4217-2026-10', $unit, $rules, $terms, RoundingMode::HalfEven, RoundingStage::AfterTax, 'q15b-half-even/1', null, RatingCanonicalJson::termsDigest($draft));
    }

    private function ensureOccurrence(Application $bApp, Caller $caller, string $scheduleRef, string $componentRef, OccurrencePurpose $purpose): string
    {
        $sched = $bApp->make(OccurrenceService::class);
        $terms = new ScheduleRevisionTerms(
            sellerRef: $caller->sellerRef,
            environment: 'test',
            agreementRef: 'agr-M1',
            componentRef: $componentRef,
            agreementRevision: 1,
            cancellationGeneration: 0,
            anchorLocal: $this->startsAt->format('Y-m-d\TH:i:s'),
            policy: new PeriodPolicy(
                timezone: 'Etc/UTC',
                frequency: 'month',
                chargeTiming: $purpose === OccurrencePurpose::RecurringCharge ? 'advance' : 'arrears',
            ),
            priceVersionRef: 'price:1',
            monetaryTermsDigest: 'sha256:'.hash('sha256', $scheduleRef.':terms'),
            externalCorrelationRef: 'host:'.$componentRef,
            fundingRevision: 1,
            purpose: $purpose->value,
        );
        $inputsDigest = 'sha256:'.hash('sha256', $scheduleRef);
        $sched->applyScheduleRevision(new ApplyScheduleRevision($caller->sellerRef, 'test', $scheduleRef, 0, 0, 1, $terms, new DateTimeImmutable('2026-01-01Z'), $inputsDigest, 'sched-rev-'.$scheduleRef));
        $receipt = $sched->ensureOccurrence(new EnsureOccurrence($caller->sellerRef, 'test', $componentRef, $purpose, $this->startsAt, $this->endsAt, $scheduleRef, 1, $inputsDigest, null, 'occ-'.$scheduleRef));

        return (string) $receipt->body()['occurrenceRef'];
    }

    private function publishZeroTaxCorrectionPolicy(Application $bApp, string $ref, DateTimeImmutable $effectiveFrom): void
    {
        $startsAt = $this->startsAt;
        $frontier = $bApp->make(TaxCorrectionPolicyFrontier::class);
        $bApp->instance(TaxSnapshotPort::class, new class($startsAt, $effectiveFrom, $ref, $frontier) implements TaxSnapshotPort {
            public function __construct(
                private readonly DateTimeImmutable $startsAt,
                private readonly DateTimeImmutable $effectiveFrom,
                private readonly string $ref,
                private readonly TaxCorrectionPolicyFrontier $frontier,
            ) {}
            public function resolve(TaxResolutionRequest $request): TaxSnapshot
            {
                return new TaxSnapshot('tax:'.$request->componentRef.':0', TaxSnapshotKind::Standard, TaxMode::NoneDeclared, 'RU', 'NONE', '0', $this->startsAt, $request->taxPoint, 'test_zero_tax', 'q15b-test', '1', $request->inputDigest, 'sha256:'.hash('sha256', 'z-ev:'.$request->componentRef));
            }
            public function resolveCorrection(TaxCorrectionRequest $request): TaxCorrectionPolicySnapshot
            {
                $snap = new TaxSnapshot('zero-tax-corr-'.$this->ref, TaxSnapshotKind::Correction, TaxMode::NoneDeclared, 'RU', 'NONE', '0', $this->startsAt, $request->originalTaxPoint, 'test_zero_tax', 'q15b-test', '1', $request->inputDigest, 'sha256:'.hash('sha256', $this->ref.':ev'));
                $policy = new TaxCorrectionPolicySnapshot($this->ref, '1', 'original_rate', $snap, $this->effectiveFrom, null, $request->inputDigest, 'sha256:'.hash('sha256', $this->ref.':po:'.$request->inputDigest), '1');
                $this->frontier->publish($policy, 'pub-tax-'.$this->ref);

                return $policy;
            }
        });
    }

    private function bootBilliumApp(Caller $caller): Application
    {
        $dbName = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $app = new Application(dirname(__DIR__, 5).'/apps/central');
        $config = new ConfigRepository([
            'packman' => ['schema' => ['auto_load_migrations' => false]],
            'billium' => [
                'environment' => 'test',
                'connection' => 'billing',
                'modules' => ['enabled' => ['platform', 'ledger', 'usage', 'rating', 'schedule']],
                'usage' => ['enabled' => true],
                'rating' => ['enabled' => true],
                'schedule' => ['enabled' => true],
            ],
            'database' => ['default' => 'billing', 'connections' => ['billing' => ['driver' => 'pgsql', 'database' => $dbName, 'username' => 'cp_worker']]],
        ]);
        $dbManager = $this->dbManager();
        $app->instance('config', $config);
        $app->instance(ConfigContract::class, $config);
        $app->instance('db', $dbManager);
        $app->instance(DatabaseManager::class, $dbManager);

        $callers = $this->callerContext($caller);
        $runner = $this->makeRunner($caller);
        $app->instance(CallerContext::class, $callers);
        $app->instance(OperationRunner::class, $runner);
        $app->instance(BilliumOptions::class, new BilliumOptions(
            connection: 'billing',
            modules: new ModulesOptions(enabled: ['platform', 'ledger', 'usage', 'rating', 'schedule']),
            usage: new OptionalModuleOptions(enabled: true),
            rating: new OptionalModuleOptions(enabled: true),
            schedule: new OptionalModuleOptions(enabled: true),
        ));
        $app->instance(Codec::class, Codec::forRevision('2026-12'));
        $app->instance(UsageAttribution::class, new class($caller, $this->startsAt, $this->endsAt) implements UsageAttribution {
            public function __construct(private readonly Caller $caller, private readonly DateTimeImmutable $startsAt, private readonly DateTimeImmutable $endsAt) {}
            public function resolve(Caller $caller, UsageFactV2 $fact): AttributionSnapshot
            {
                return new AttributionSnapshot($this->caller->sellerRef, $fact->attribution, 'mapping:M1-token-v1', $this->startsAt->format('Y-m-d\TH:i:s.u\Z'), $this->endsAt->format('Y-m-d\TH:i:s.u\Z'), '2026-10', $this->startsAt->format('Y-m-d\TH:i:s.u\Z'), $this->endsAt->format('Y-m-d\TH:i:s.u\Z'));
            }
        });
        $app->instance(TaxSnapshotPort::class, new class($this->startsAt) implements TaxSnapshotPort {
            public function __construct(private readonly DateTimeImmutable $effectiveDate) {}
            public function resolve(TaxResolutionRequest $request): TaxSnapshot
            {
                return new TaxSnapshot(
                    snapshotRef: 'tax:'.$request->componentRef.':0',
                    kind: TaxSnapshotKind::Standard,
                    mode: TaxMode::NoneDeclared,
                    jurisdiction: 'RU',
                    taxCode: 'NONE',
                    rate: '0',
                    effectiveDate: $this->effectiveDate,
                    taxPoint: $request->taxPoint,
                    noTaxReason: 'test_zero_tax',
                    resolver: 'q15b-test',
                    resolverVersion: '1',
                    inputDigest: $request->inputDigest,
                    evidenceDigest: 'sha256:'.hash('sha256', 'z-ev:'.$request->componentRef),
                );
            }
            public function resolveCorrection(TaxCorrectionRequest $request): TaxCorrectionPolicySnapshot { throw new LogicException('Not configured'); }
        });

        $app->singleton(\Billium\Core\Contracts\Modules\ModuleRegistry::class, static fn () => \Billium\Core\Internal\Modules\ModuleCatalog::packaged());
        $app->register(\Billium\Platform\Laravel\PlatformServiceProvider::class);
        $app->register(LedgerServiceProvider::class);
        $app->register(UsageServiceProvider::class);
        $app->register(ScheduleServiceProvider::class);
        $app->register(RatingServiceProvider::class);
        $this->ownerDb()->table('billing.billium_installation_state')->insertOrIgnore(['installation_ref' => $caller->installationRef]);
        // Note: pinned billium-php 535a5b2 DatabaseAggregationQueries/DatabaseRatingPreparer query outside tx without setting GUC.
        $this->billingDb?->statement("SELECT set_config('billium.seller_ref', ?, false), set_config('billium.environment', 'test', false), set_config('billium.installation_ref', ?, false)", [$caller->sellerRef, $caller->installationRef]);
        $app->boot();

        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Config::swap($config);
        DB::swap($dbManager);

        return $app;
    }

    private function bootRelayApp(string $space, Caller $caller): Application
    {
        $dbName = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $app = new Application(dirname(__DIR__, 5).'/apps/central');
        $config = new ConfigRepository([
            'packman' => ['schema' => ['auto_load_migrations' => false]],
            'billium' => ['environment' => 'test', 'schema' => 'billing', 'connection' => 'billing'],
            'saas_billing' => ['process_ref' => 'q15b-relay'],
            'tariffler' => [
                'connection' => 'control_plane', 'schema' => 'entitlements', 'auto_load_migrations' => false,
                'space_id' => $space, 'billable_feed_reader' => 'v2', 'billable_feed_ack' => 'v2',
                'billable_feed_ack_v2_stopped' => false, 'billable_feed_allowed_installations' => [self::INSTALLATION],
                'billable_feed_keys_dir' => $this->keysDir, 'seller_namespace' => 'flexcrm',
                'seller_type' => 'seller', 'billium_source_namespace' => 'flexcrm', 'billium_source_type' => 'source',
            ],
            'database' => [
                'default' => 'control_plane',
                'connections' => [
                    'central' => ['driver' => 'pgsql', 'database' => $dbName, 'username' => 'cp_worker', 'prefix' => ''],
                    'control_plane' => ['driver' => 'pgsql', 'database' => $dbName, 'username' => 'cp_worker', 'prefix' => ''],
                    'control_plane::direct' => ['driver' => 'pgsql', 'database' => $dbName, 'username' => 'cp_worker', 'prefix' => ''],
                    'billing' => ['driver' => 'pgsql', 'database' => $dbName, 'username' => 'cp_worker', 'prefix' => ''],
                ],
            ],
        ]);
        $dbManager = $this->dbManager();
        $app->instance('config', $config);
        $app->instance(ConfigContract::class, $config);
        $app->instance('db', $dbManager);
        $app->instance(DatabaseManager::class, $dbManager);
        $app->register(EntitlementsServiceProvider::class);
        $app->register(SaasBillingServiceProvider::class);
        $callers = $this->callerContext($caller);
        $app->instance(ClockInterface::class, new MockClock($this->now->format('Y-m-d\TH:i:s\Z')));
        $app->instance(CallerContext::class, $callers);
        $runner = $this->makeRunner($caller);
        $options = new BilliumOptions(connection: 'billing');
        $app->instance(BilliumUsageFactV2Ingester::class, new BilliumUsageFactV2Ingester(
            $dbManager, $runner, $callers, $options, new BilliumRlsSessionBridge($dbManager, $callers, 'test'),
            new JcsCanonicalizer(), new UsageFactV2Mapper(),
            new DatabaseSourceCompletenessIntake($runner, $callers, new AggregateStore($dbManager, $callers, $options)),
        ));
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Config::swap($config);
        DB::swap($dbManager);
        self::assertInstanceOf(Ed25519WindowClosureSigner::class, $app->make(BillableWindowClosure::class));
        self::assertInstanceOf(Ed25519WindowClosureVerifier::class, $app->make(Ed25519WindowClosureVerifier::class));

        return $app;
    }

    private function bootEnvironment(): void
    {
        $host = $this->requiredEnv('FLEXCRM_DB_CONTROL_HOST');
        $port = $this->requiredEnv('FLEXCRM_DB_CONTROL_PORT');
        $database = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $workerPass = $this->requiredEnv('FLEXCRM_DB_PASSWORD_CP_WORKER');
        $ownerPass = $this->requiredEnv('FLEXCRM_DB_CONTROL_PASSWORD');
        $connect = static function (string $user, string $pass, string $searchPath) use ($host, $port, $database): PDO {
            $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$database};connect_timeout=5", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
            ]);
            $pdo->exec("SET search_path = {$searchPath}");

            return $pdo;
        };
        $this->workerDb = new PostgresConnection($connect('cp_worker', $workerPass, self::SEARCH_PATH), $database, '', ['name' => 'control_plane', 'username' => 'cp_worker']);
        $this->directDb = new PostgresConnection($connect('cp_worker', $workerPass, self::SEARCH_PATH), $database, '', ['name' => 'control_plane::direct', 'username' => 'cp_worker']);
        $this->billingDb = new class($connect('cp_worker', $workerPass, 'billing, ext, pg_temp'), $database, '', ['name' => 'billing', 'username' => 'cp_worker']) extends PostgresConnection {
            private static function rewrite(string $q): string { return str_replace(['public.billium_', 'public."billium_'], ['billing.billium_', 'billing."billium_'], $q); }
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array { return parent::select(self::rewrite($query), $bindings, $useReadPdo, $fetchUsing); }
            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return parent::selectOne(self::rewrite($query), $bindings, $useReadPdo); }
            public function statement($query, $bindings = []): bool { return parent::statement(self::rewrite($query), $bindings); }
            public function insert($query, $bindings = []): bool { return parent::insert(self::rewrite($query), $bindings); }
            public function update($query, $bindings = []): int { return parent::update(self::rewrite($query), $bindings); }
        };
        $ownerPdo = $connect('cp_migrator', $ownerPass, self::SEARCH_PATH);
        $ownerPdo->exec('SET ROLE cp_owner');
        $this->ownerDb = new PostgresConnection($ownerPdo, $database, '', ['name' => 'owner', 'username' => 'cp_migrator']);
    }

    private function seedSigningKey(): void
    {
        $seed = hash('sha256', 'q15b-ed25519-test-seed', true);
        $pair = sodium_crypto_sign_seed_keypair($seed);
        $dir = sys_get_temp_dir().'/q15b-keys-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        file_put_contents($dir.'/keys.json', json_encode(['active' => self::KEY_ID, 'keys' => [self::KEY_ID => base64_encode($seed)]], JSON_THROW_ON_ERROR));
        $this->keysDir = $dir;
        $this->ownerDb()->table('entitlements.cp_signing_keys')->insertOrIgnore([
            'key_id' => self::KEY_ID, 'purpose' => 'billable_feed', 'status' => 'active',
            'public_key_hex' => bin2hex(sodium_crypto_sign_publickey($pair)), 'secret_ref' => 'secret://q15b-test',
            'activated_at' => '2026-09-01T00:00:00Z',
        ]);
    }

    private function attestEmptyInput(string $space, string $windowId, int $generation): void
    {
        $rows = $this->workerDb()->table('entitlements.trf_source_inputs')
            ->where(['space_id' => $space, 'window_id' => $windowId, 'input_partition' => 'worker/2026-10'])
            ->orderBy('source_seq')
            ->get(['source_seq', 'input_digest']);
        $count = (string) $rows->count();
        $first = $rows->isEmpty() ? null : (string) $rows->first()->source_seq;
        $last = $rows->isEmpty() ? null : (string) $rows->last()->source_seq;
        $digest = \Tariffler\Quotas\Delivery\DeliveryDigest::pairs((static function () use ($rows): \Generator {
            foreach ($rows as $row) {
                yield [(string) $row->source_seq, (string) $row->input_digest];
            }
        })());
        $source = new Ref('flexcrm', 'source', 'worker');
        $record = new RecordSourceInput($this->streamStore());
        self::assertTrue($record->attest($space, $windowId, 'worker/2026-10', $source, $generation, $first, $last, $count, $digest, $this->endsAt));
    }

    private function resolveRelay(Application $app): BillableFeedRelayAdapter
    {
        $relay = $app->make(UsageRelay::class);
        self::assertInstanceOf(BillableFeedRelayAdapter::class, $relay);

        return $relay;
    }

    private function streamStore(): StreamStore
    {
        return new StreamStore(new UsageStore(new QuotaStore(), new AuthorityHeads(), new CommandJournal()));
    }

    private function dbManager(): DatabaseManager
    {
        $worker = $this->workerDb();
        $direct = $this->directDb ?? throw new LogicException('Direct DB not booted.');
        $billing = $this->billingDb ?? throw new LogicException('Billing DB not booted.');
        $manager = $this->createStub(DatabaseManager::class);
        $manager->method('connection')->willReturnCallback(static fn (?string $name = null): PostgresConnection => match ($name) {
            'billing' => $billing, 'control_plane::direct', 'pgsql::direct' => $direct, 'central', 'control_plane', 'pgsql', null => $worker,
            default => throw new InvalidArgumentException("Unexpected connection: {$name}"),
        });
        $manager->method('getConnections')->willReturn(['central' => $worker, 'control_plane' => $worker, 'control_plane::direct' => $direct, 'billing' => $billing]);

        return $manager;
    }

    private function makeRunner(Caller $caller): DatabaseOperationRunner
    {
        $billing = $this->billingDb ?? throw new LogicException('Billing DB not booted.');
        $callers = $this->callerContext($caller);
        $admission = $this->createStub(RootAdmission::class);
        $admission->method('admitSession')->willReturnCallback(static fn (TransactionContext $tx): ?int => $tx->spec()->mode->financial() ? 1 : null);
        $admission->method('appendCommit')->willReturn(1);
        $admission->method('admitModules')->willReturnCallback(static fn (TransactionContext $tx): array => array_fill_keys($tx->spec()->modules, 1));

        return new DatabaseOperationRunner($billing, static fn (): CallerContext => $callers, new DatabaseIdempotencyStore($billing, 1000), $admission);
    }

    private function callerContext(Caller $caller): CallerContext
    {
        $ctx = $this->createStub(CallerContext::class);
        $ctx->method('current')->willReturn($caller);

        return $ctx;
    }

    private function revokeLegacyOutboxUpdate(): void
    {
        $this->ownerDb()->statement('REVOKE UPDATE (ack_digest, ack_receipt, ack_conflicted) ON entitlements.trf_outbox FROM cp_worker');
    }

    private function capUsed(string $space, string $payer): string
    {
        return (string) $this->workerDb()->table('entitlements.trf_consent_windows')->where('space_id', $space)->where('payer_ref', (new Ref('flexcrm', 'payer', $payer))->key())->value('used');
    }

    private function checkpointCount(Caller $caller, string $space, string $windowId): int
    {
        return $this->workerDb()->table('entitlements.cp_billable_feed_checkpoints')->where([
            'installation_ref' => $caller->installationRef, 'seller_ref' => $caller->sellerRef,
            'environment' => $caller->environment, 'source_ref' => self::SOURCE,
            'space_id' => $space, 'window_id' => $windowId,
        ])->count();
    }

    private function maxCheckpointWatermark(Caller $caller, string $space, string $windowId): string
    {
        return (string) $this->workerDb()->table('entitlements.cp_billable_feed_checkpoints')->where([
            'installation_ref' => $caller->installationRef, 'seller_ref' => $caller->sellerRef,
            'environment' => $caller->environment, 'source_ref' => self::SOURCE,
            'space_id' => $space, 'window_id' => $windowId,
        ])->max('watermark');
    }

    private function usageFactCount(Caller $caller, string $factId): int
    {
        return $this->billingDb->transaction(function () use ($caller, $factId): int {
            RlsSessionContext::apply($this->billingDb, $caller);

            return $this->billingDb->table('billing.billium_usage_fact')->where('fact_id', $factId)->count();
        });
    }

    private function invoiceStatus(Caller $caller, string $ref): string
    {
        return $this->billingDb->transaction(function () use ($caller, $ref): string {
            RlsSessionContext::apply($this->billingDb, $caller);

            return $this->billingDb->table('billing.billium_invoice')->where(['seller_ref' => $caller->sellerRef, 'invoice_ref' => $ref])->value('status');
        });
    }

    private function invoiceTotalMinor(Caller $caller, string $ref): int
    {
        return $this->billingDb->transaction(function () use ($caller, $ref): int {
            RlsSessionContext::apply($this->billingDb, $caller);

            return (int) $this->billingDb->table('billing.billium_invoice')->where(['seller_ref' => $caller->sellerRef, 'invoice_ref' => $ref])->value('total_minor');
        });
    }

    private function invoiceCount(Caller $caller, string $account): int
    {
        return $this->billingDb->transaction(function () use ($caller, $account): int {
            RlsSessionContext::apply($this->billingDb, $caller);

            return $this->billingDb->table('billing.billium_invoice')->where(['seller_ref' => $caller->sellerRef, 'billing_account_ref' => $account])->count();
        });
    }

    private function creditNoteCount(Caller $caller, string $account): int
    {
        return $this->billingDb->transaction(function () use ($caller, $account): int {
            RlsSessionContext::apply($this->billingDb, $caller);

            return $this->billingDb->table('billing.billium_credit_note')->where(['seller_ref' => $caller->sellerRef, 'billing_account_ref' => $account])->count();
        });
    }

    private function creditNoteTotalMinor(Caller $caller, string $account): int
    {
        return $this->billingDb->transaction(function () use ($caller, $account): int {
            RlsSessionContext::apply($this->billingDb, $caller);

            return (int) $this->billingDb->table('billing.billium_credit_note')->where(['seller_ref' => $caller->sellerRef, 'billing_account_ref' => $account])->sum('amount_minor');
        });
    }

    private function accountObligationTotal(Caller $caller, string $account): int
    {
        return $this->billingDb->transaction(function () use ($caller, $account): int {
            RlsSessionContext::apply($this->billingDb, $caller);

            return (int) $this->billingDb->table('billing.billium_obligation')->where(['seller_ref' => $caller->sellerRef, 'billing_account_ref' => $account])->sum('amount_due_minor');
        });
    }

    private function accountObligationCount(Caller $caller, string $account): int
    {
        return $this->billingDb->transaction(function () use ($caller, $account): int {
            RlsSessionContext::apply($this->billingDb, $caller);

            return $this->billingDb->table('billing.billium_obligation')->where(['seller_ref' => $caller->sellerRef, 'billing_account_ref' => $account])->count();
        });
    }

    private function assertSqlState(string $state, callable $write): void
    {
        try {
            $write();
            self::fail("Expected SQLSTATE {$state}.");
        } catch (Throwable $e) {
            self::assertTrue(CommandJournal::hasSqlState($e, $state), $e->getMessage());
        }
    }

    private function workerDb(): PostgresConnection
    {
        return $this->workerDb ?? throw new LogicException('Worker DB not booted.');
    }

    private function ownerDb(): PostgresConnection
    {
        return $this->ownerDb ?? throw new LogicException('Owner DB not booted.');
    }

    private function requiredEnv(string $name): string
    {
        $val = getenv($name);
        self::assertIsString($val, "Missing env {$name}");
        self::assertNotSame('', $val, "Empty env {$name}");

        return $val;
    }
}
