<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Operations\CrmOperationIntentRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\PaymentAdapter;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\RefundAdapter;
use Commerz\Money\Money;
use Commerz\Pagination\Page;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Payments\Contracts\Payments;
use Commerz\Sales\Payments\Data\InitiatePayment;
use Commerz\Sales\Payments\Data\ListPayments;
use Commerz\Sales\Payments\Data\PaymentEventResult;
use Commerz\Sales\Payments\Data\PaymentId;
use Commerz\Sales\Payments\Data\PaymentView;
use Commerz\Sales\Payments\Data\ReconcilePayment;
use Commerz\Sales\Payments\Data\RecordPaymentEvent;
use Commerz\Sales\Payments\Enums\PaymentEventOutcome;
use Commerz\Sales\Payments\Enums\PaymentStatus;
use Commerz\Sales\Refunds\Contracts\Refunds;
use Commerz\Sales\Refunds\Data\IssueRefund;
use Commerz\Sales\Refunds\Data\ListRefunds;
use Commerz\Sales\Refunds\Data\ReconcileRefund;
use Commerz\Sales\Refunds\Data\RecordRefundEvent;
use Commerz\Sales\Refunds\Data\RefundEventResult;
use Commerz\Sales\Refunds\Data\RefundId;
use Commerz\Sales\Refunds\Data\RefundView;
use Commerz\Sales\Refunds\Enums\RefundStatus;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Commerce\Application\Actions\ApplyPaymentReceiptAction;
use FlexCrm\Modules\Commerce\Application\Actions\StartOrderPaymentAction;
use FlexCrm\Modules\Commerce\Application\Queries\ReadOrderPaymentAttemptQuery;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\SimulatedPaymentGateway;
use FlexCrm\Modules\Commerce\Infrastructure\Queue\OrderPaymentWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ApplyPaymentReceiptRepository;
use FlexCrm\Modules\Commerce\Presentation\Wire\ApplyPaymentReceiptWireHandler;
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
final class ApplyPaymentReceiptTest extends TestCase
{
    private const string ACCOUNT_ID = '90000000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '10000000-0000-7000-8000-000000000001';
    private const string ACTOR_1 = '20000000-0000-7000-8000-000000000001';
    private const string INCARNATION = '09000000-0000-7000-8000-000000000002';
    private const string GENERATION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $database = '';
    private ?PDO $adminPdo = null;
    private ?PDO $runtimePdo = null;
    private ?PDO $workerPdo = null;
    private ?PostgresConnection $connection = null;
    private ?PostgresConnection $workerConnection = null;

    protected function setUp(): void
    {
        parent::setUp();

        $runId = getenv('FLEXCRM_TEST_RUN_ID') ?: bin2hex(random_bytes(4));
        $this->database = 'flexcrm_test_'.strtolower($runId).'_f84pay_'.bin2hex(random_bytes(3));

        $this->adminPdo = $this->connectPdo($this->env('TEST_PGMAINTENANCE_DB', 'postgres'));
        $this->adminPdo->exec('CREATE DATABASE '.$this->database.' TEMPLATE template_flexcrm_v1');

        $dbAdmin = $this->connectPdo($this->database);
        $dbAdmin->exec(
            "INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation) VALUES (true, 'tenant.binding/1', 'tenant-postgres', 'account:".self::ACCOUNT_ID."', '".self::INCARNATION."', '".self::GENERATION."') ON CONFLICT (singleton) DO UPDATE SET resource_ref = EXCLUDED.resource_ref, incarnation = EXCLUDED.incarnation, recovery_generation = EXCLUDED.recovery_generation;"
        );
        $dbAdmin = null;

        $this->runtimePdo = $this->connectPdo($this->database);
        $this->runtimePdo->exec('SET SESSION AUTHORIZATION crm_core_runtime');
        $this->setActorScope($this->runtimePdo, self::COMPANY_A, self::ACTOR_1);
        $this->connection = new PostgresConnection($this->runtimePdo, $this->database);

        $this->workerPdo = $this->connectPdo($this->database);
        $this->workerPdo->exec('SET SESSION AUTHORIZATION crm_core_worker');
        $this->setActorScope($this->workerPdo, self::COMPANY_A, self::ACTOR_1);
        $this->workerConnection = new PostgresConnection($this->workerPdo, $this->database);
    }

    protected function tearDown(): void
    {
        $this->connection = null;
        $this->workerConnection = null;
        $this->runtimePdo = null;
        $this->workerPdo = null;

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

    public function testStartPaymentPersistsIntentAndReadAttemptAwaitsServerConfirmation(): void
    {
        $gateway = new SimulatedPaymentGateway();
        $fakePayments = $this->makeFakePayments();
        $repo = $this->makeRepository();

        $orderId = UuidV7::generate();
        $storeId = UuidV7::generate();

        $start = new StartOrderPaymentAction($repo, $gateway, new PaymentAdapter($fakePayments));
        $started = $start->execute($orderId, [
            'storeId' => $storeId,
            'amountMinor' => 15000,
            'currency' => 'RUB',
            'method' => 'card',
        ]);

        self::assertNotEmpty($started['operationId']);
        self::assertStringContainsString('/pay/sim/', $started['actionUrl']);
        self::assertTrue($started['awaitingServerConfirmation']);
        self::assertSame('requires_action', $started['paymentStatus']);

        // Reading the same attempt keeps awaitingServerConfirmation = true until signed callback confirms.
        $read = new ReadOrderPaymentAttemptQuery($repo);
        $attempt = $read->execute($orderId, $started['attemptId']);
        self::assertSame($started['operationId'], $attempt['operationId']);
        self::assertSame($started['actionUrl'], $attempt['actionUrl']);
        self::assertTrue($attempt['awaitingServerConfirmation']);
        self::assertSame('requires_action', $attempt['paymentStatus']);
        self::assertSame('reserved', $attempt['stockStatus']);
    }

    public function testSignedPaymentCallbackAppliesOnceAndRejectsDuplicateForeignOrderAndMismatch(): void
    {
        $gateway = new SimulatedPaymentGateway();
        $fakePayments = $this->makeFakePayments();
        $fakeRefunds = $this->makeFakeRefunds();
        $repo = $this->makeRepository();

        $orderId = UuidV7::generate();
        $storeId = UuidV7::generate();

        $start = new StartOrderPaymentAction($repo, $gateway, new PaymentAdapter($fakePayments));
        $started = $start->execute($orderId, [
            'storeId' => $storeId,
            'amountMinor' => 12000,
            'currency' => 'RUB',
            'method' => 'sbp',
        ]);

        $action = new ApplyPaymentReceiptAction($repo, new PaymentAdapter($fakePayments), new RefundAdapter($fakeRefunds));
        $wire = new ApplyPaymentReceiptWireHandler($gateway, $action);

        $callbackPayload = [
            'receiptKind' => 'payment',
            'gateway' => SimulatedPaymentGateway::GATEWAY_CODE,
            'externalEventId' => 'evt-pay-001',
            'orderId' => $orderId,
            'storeId' => $storeId,
            'attemptId' => $started['attemptId'],
            'paymentReference' => $started['paymentReference'],
            'externalPaymentId' => $started['externalPaymentId'],
            'eventType' => 'captured',
            'amountMinor' => 12000,
            'currency' => 'RUB',
        ];
        $sig = $gateway->signCallback($callbackPayload);

        self::assertNull($repo->findPaymentIntentScoped($orderId));
        self::assertNull($repo->findPaymentIntentScoped($orderId, $started['attemptId'], 'mismatched-reference'));
        self::assertNull($repo->findPaymentIntentScoped($orderId, UuidV7::generate(), $started['paymentReference']));

        // 1. Valid signed callback applies once.
        $first = $wire->handle(SimulatedPaymentGateway::CALLBACK_PRINCIPAL, $callbackPayload, $sig);
        self::assertSame('captured', $first['paymentStatus']);
        self::assertFalse($first['duplicate']);
        self::assertTrue($first['fulfillmentAllowed']);
        self::assertFalse($first['salesStageMutated']);

        // 2. Duplicate callback does not produce a second payment.
        $dup = $wire->handle(SimulatedPaymentGateway::CALLBACK_PRINCIPAL, $callbackPayload, $sig);
        self::assertTrue($dup['duplicate']);
        self::assertSame($first['paymentId'], $dup['paymentId']);

        // 3. Wrong principal rejected.
        try {
            $wire->handle('untrusted-caller', $callbackPayload, $sig);
            self::fail('Expected wrong principal to be denied.');
        } catch (DomainProblem $e) {
            self::assertNotEmpty($e->errorCode);
        }

        // 4. Amount mismatch rejected.
        $badAmount = $callbackPayload;
        $badAmount['amountMinor'] = 99999;
        $badAmount['externalEventId'] = 'evt-pay-002';
        try {
            $wire->handle(SimulatedPaymentGateway::CALLBACK_PRINCIPAL, $badAmount, $gateway->signCallback($badAmount));
            self::fail('Expected amount mismatch to be rejected.');
        } catch (DomainProblem $e) {
            self::assertNotEmpty($e->errorCode);
        }

        // 5. Foreign order rejected.
        $foreignOrder = $callbackPayload;
        $foreignOrder['orderId'] = UuidV7::generate();
        $foreignOrder['externalEventId'] = 'evt-pay-003';
        try {
            $wire->handle(SimulatedPaymentGateway::CALLBACK_PRINCIPAL, $foreignOrder, $gateway->signCallback($foreignOrder));
            self::fail('Expected foreign order to be rejected.');
        } catch (DomainProblem $e) {
            self::assertSame('commerce.payment_attempt_not_found', $e->errorCode);
        }
    }

    public function testLatePaymentConfirmationWithReleasedReservationOpensReconciliationWithoutShipping(): void
    {
        $gateway = new SimulatedPaymentGateway();
        $fakePayments = $this->makeFakePayments();
        $fakeRefunds = $this->makeFakeRefunds();
        $repo = $this->makeRepository();

        $orderId = UuidV7::generate();
        $storeId = UuidV7::generate();

        $start = new StartOrderPaymentAction($repo, $gateway, new PaymentAdapter($fakePayments));
        $started = $start->execute($orderId, [
            'storeId' => $storeId,
            'amountMinor' => 8000,
            'currency' => 'RUB',
            'method' => 'card',
        ]);

        $wire = new ApplyPaymentReceiptWireHandler($gateway, new ApplyPaymentReceiptAction($repo, new PaymentAdapter($fakePayments), new RefundAdapter($fakeRefunds)));
        $payload = [
            'receiptKind' => 'payment',
            'gateway' => SimulatedPaymentGateway::GATEWAY_CODE,
            'externalEventId' => 'evt-late-001',
            'orderId' => $orderId,
            'storeId' => $storeId,
            'attemptId' => $started['attemptId'],
            'paymentReference' => $started['paymentReference'],
            'externalPaymentId' => $started['externalPaymentId'],
            'eventType' => 'captured',
            'amountMinor' => 8000,
            'currency' => 'RUB',
        ];

        $result = $wire->handle(
            SimulatedPaymentGateway::CALLBACK_PRINCIPAL,
            $payload,
            $gateway->signCallback($payload),
            ['reservationReleased' => true],
        );

        self::assertTrue($result['needsReconciliation']);
        self::assertFalse($result['fulfillmentAllowed']);
        self::assertSame('reconciliation_required', $result['stockStatus']);
        self::assertFalse($result['salesStageMutated']);
    }

    public function testTwoPartialRefundsConfirmInReverseOrderAndUncertainReconcilesWithoutDuplicatePayout(): void
    {
        $gateway = new SimulatedPaymentGateway();
        $fakePayments = $this->makeFakePayments();
        $fakeRefunds = $this->makeFakeRefunds();
        $repo = $this->makeRepository();

        $orderId = UuidV7::generate();
        $storeId = UuidV7::generate();
        $paymentId = UuidV7::generate();

        $ref1 = $repo->enqueueRefundIssue($orderId, 'refund:test:1', ['idx' => 1], [
            'orderId' => $orderId,
            'storeId' => $storeId,
            'paymentId' => $paymentId,
            'amountMinor' => 3000,
            'currency' => 'RUB',
            'gateway' => SimulatedPaymentGateway::GATEWAY_CODE,
            'refundReference' => 'REF-PARTIAL-01',
            'externalRefundId' => 'sim_ref_01',
        ]);

        $ref2 = $repo->enqueueRefundIssue($orderId, 'refund:test:2', ['idx' => 2], [
            'orderId' => $orderId,
            'storeId' => $storeId,
            'paymentId' => $paymentId,
            'amountMinor' => 2000,
            'currency' => 'RUB',
            'gateway' => SimulatedPaymentGateway::GATEWAY_CODE,
            'refundReference' => 'REF-PARTIAL-02',
            'externalRefundId' => 'sim_ref_02',
        ]);

        $wire = new ApplyPaymentReceiptWireHandler($gateway, new ApplyPaymentReceiptAction($repo, new PaymentAdapter($fakePayments), new RefundAdapter($fakeRefunds)));

        // Arrive in REVERSE order: refund #2 first, then refund #1.
        $cb2 = [
            'receiptKind' => 'refund',
            'gateway' => SimulatedPaymentGateway::GATEWAY_CODE,
            'externalEventId' => 'evt-ref-02',
            'orderId' => $orderId,
            'storeId' => $storeId,
            'paymentId' => $paymentId,
            'refundReference' => 'REF-PARTIAL-02',
            'externalRefundId' => 'sim_ref_02',
            'eventType' => 'succeeded',
            'amountMinor' => 2000,
            'currency' => 'RUB',
        ];
        $res2 = $wire->handle(SimulatedPaymentGateway::CALLBACK_PRINCIPAL, $cb2, $gateway->signCallback($cb2));
        self::assertSame($ref2['operation_id'], $res2['operationId']);
        self::assertSame('succeeded', $res2['refundStatus']);

        $cb1 = [
            'receiptKind' => 'refund',
            'gateway' => SimulatedPaymentGateway::GATEWAY_CODE,
            'externalEventId' => 'evt-ref-01',
            'orderId' => $orderId,
            'storeId' => $storeId,
            'paymentId' => $paymentId,
            'refundReference' => 'REF-PARTIAL-01',
            'externalRefundId' => 'sim_ref_01',
            'eventType' => 'succeeded',
            'amountMinor' => 3000,
            'currency' => 'RUB',
        ];
        $res1 = $wire->handle(SimulatedPaymentGateway::CALLBACK_PRINCIPAL, $cb1, $gateway->signCallback($cb1));
        self::assertSame($ref1['operation_id'], $res1['operationId']);
        self::assertSame('succeeded', $res1['refundStatus']);

        // Test uncertain outcome reconciliation via OrderPaymentWorker without duplicate payout.
        $worker = new OrderPaymentWorker(OrderPaymentWorker::KIND_REFUND);
        $gateway->setSimulateUncertainOnNextRefund(true);
        $idemKey = 'refund:uncertain:'.$ref1['operation_id'];

        // Claim the intent via SECURITY DEFINER crm.claim_operation_intents_v1 under crm_core_worker.
        $claimedRows = $this->workerConnection->select(
            "SELECT * FROM crm.claim_operation_intents_v1(?::uuid, ?::uuid, ?, 'pending', 10, 60, ?, ?)",
            [self::ACCOUNT_ID, self::COMPANY_A, OrderPaymentWorker::KIND_REFUND, self::INCARNATION, self::GENERATION],
        );
        $claimedRow = null;
        foreach ($claimedRows as $row) {
            if ((string) $row->operation_id === (string) $ref1['operation_id']) {
                $claimedRow = $row;
                break;
            }
        }
        self::assertNotNull($claimedRow, 'Expected refund intent #1 to be claimed by worker');

        $claimed = [
            'operationId' => (string) $claimedRow->operation_id,
            'operationKind' => OrderPaymentWorker::KIND_REFUND,
            'subjectId' => $orderId,
            'state' => 'submitting',
            'leaseToken' => (string) $claimedRow->lease_token,
            'fencingToken' => (int) $claimedRow->fencing_token,
            'idemKey' => $idemKey,
            'payload' => ['orderId' => $orderId, 'paymentId' => $paymentId, 'amountMinor' => 3000, 'currency' => 'RUB'],
        ];

        $attempt1 = $worker->processClaimed(
            $this->workerConnection,
            self::ACCOUNT_ID,
            self::COMPANY_A,
            $claimed,
            static fn (array $p): array => [
                'resultRef' => $gateway->issueRefund($p['orderId'], $p['paymentId'], $p['amountMinor'], $p['currency'], $idemKey)['externalRefundId'],
            ],
            static fn (): ?array => null,
        );
        self::assertSame('uncertain', $attempt1['outcome']);
        self::assertTrue($attempt1['settled']);
        self::assertSame(1, $gateway->refundIssueCalls());

        // Second pass: make uncertain intent immediately available and re-claim via worker function.
        $this->adminPdo->exec("SELECT 1");
        $dbAdmin = $this->connectPdo($this->database);
        $dbAdmin->exec("UPDATE crm.operation_intents SET available_at = now() - interval '1 second' WHERE operation_id = '{$ref1['operation_id']}'::uuid");
        $dbAdmin = null;

        $reclaimedRows = $this->workerConnection->select(
            "SELECT * FROM crm.claim_operation_intents_v1(?::uuid, ?::uuid, ?, 'uncertain', 10, 60, ?, ?)",
            [self::ACCOUNT_ID, self::COMPANY_A, OrderPaymentWorker::KIND_REFUND, self::INCARNATION, self::GENERATION],
        );
        $reclaimedRow = null;
        foreach ($reclaimedRows as $row) {
            if ((string) $row->operation_id === (string) $ref1['operation_id']) {
                $reclaimedRow = $row;
                break;
            }
        }
        self::assertNotNull($reclaimedRow, 'Expected uncertain refund intent #1 to be re-claimed');

        $claimed['state'] = 'uncertain';
        $claimed['leaseToken'] = (string) $reclaimedRow->lease_token;
        $claimed['fencingToken'] = (int) $reclaimedRow->fencing_token;

        $reconciledRef = UuidV7::generate();
        $attempt2 = $worker->processClaimed(
            $this->workerConnection,
            self::ACCOUNT_ID,
            self::COMPANY_A,
            $claimed,
            static function (): array {
                throw new RuntimeException('Must not re-issue refund when reconciling uncertain intent.');
            },
            static function () use ($gateway, $idemKey, $reconciledRef): ?array {
                $found = $gateway->reconcileRefundByIdempotencyKey($idemKey);

                return $found !== null ? ['resultRef' => $reconciledRef] : null;
            },
        );
        self::assertSame('succeeded', $attempt2['outcome']);
        self::assertTrue($attempt2['settled']);
        self::assertTrue($attempt2['reconciled']);
        self::assertSame(1, $gateway->refundIssueCalls());
    }

    private function makeRepository(): ApplyPaymentReceiptRepository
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

        return new ApplyPaymentReceiptRepository($port, new CrmOperationIntentRepository($port, new JcsCanonicalizer()));
    }

    private function makeFakePayments(): Payments
    {
        return new class implements Payments
        {
            /** @var array<string, PaymentId> */
            private array $events = [];

            public function initiate(InitiatePayment $command): PaymentView
            {
                $now = new DateTimeImmutable();

                return new PaymentView(
                    id: PaymentId::fromString(UuidV7::generate()),
                    order: $command->order,
                    gateway: $command->gateway,
                    reference: 'PAY-REF',
                    externalId: 'ext-pay',
                    status: PaymentStatus::RequiresAction,
                    amount: $command->amount ?? Money::ofMinor(100, 'RUB'),
                    authorized: Money::zero('RUB'),
                    captured: Money::zero('RUB'),
                    refunded: Money::zero('RUB'),
                    actionUrl: (string) ($command->meta['actionUrl'] ?? '/pay/sim/1'),
                    meta: $command->meta,
                    attempts: 1,
                    errorCode: null,
                    errorMessage: null,
                    createdAt: $now,
                    updatedAt: $now,
                );
            }

            public function recordEvent(RecordPaymentEvent $command): PaymentEventResult
            {
                if (isset($this->events[$command->externalEventId])) {
                    return new PaymentEventResult(
                        payment: $this->events[$command->externalEventId],
                        duplicate: true,
                        outcome: PaymentEventOutcome::Ignored,
                        status: PaymentStatus::Captured,
                    );
                }
                $id = PaymentId::fromString(UuidV7::generate());
                $this->events[$command->externalEventId] = $id;

                return new PaymentEventResult(
                    payment: $id,
                    duplicate: false,
                    outcome: PaymentEventOutcome::Applied,
                    status: PaymentStatus::Captured,
                );
            }

            public function reconcile(ReconcilePayment $command): PaymentView { throw new RuntimeException('unused'); }
            public function find(PaymentId $id): PaymentView { throw new RuntimeException('unused'); }
            public function list(ListPayments $query): Page { return new Page([], null, false); }
        };
    }

    private function makeFakeRefunds(): Refunds
    {
        return new class implements Refunds
        {
            /** @var array<string, RefundId> */
            private array $events = [];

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

            public function recordEvent(RecordRefundEvent $command): RefundEventResult
            {
                if (isset($this->events[$command->externalEventId])) {
                    return new RefundEventResult(
                        refund: $this->events[$command->externalEventId],
                        duplicate: true,
                        outcome: PaymentEventOutcome::Ignored,
                        status: RefundStatus::Succeeded,
                    );
                }
                $id = RefundId::fromString(UuidV7::generate());
                $this->events[$command->externalEventId] = $id;

                return new RefundEventResult(
                    refund: $id,
                    duplicate: false,
                    outcome: PaymentEventOutcome::Applied,
                    status: $command->succeeded ? RefundStatus::Succeeded : RefundStatus::Failed,
                );
            }

            public function reconcile(ReconcileRefund $command): RefundView { throw new RuntimeException('unused'); }
            public function find(RefundId $id): RefundView { throw new RuntimeException('unused'); }
            public function list(ListRefunds $query): Page { return new Page([], null, false); }
        };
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
