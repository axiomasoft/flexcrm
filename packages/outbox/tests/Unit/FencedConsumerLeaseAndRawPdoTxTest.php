<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Unit;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Consumer\WorkerLease;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Outbox\Writer\OutboxIoInTransactionException;
use Illuminate\Database\Connection;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

/**
 * Mandatory regression tests for Bug #17 + S17-3:
 * - Auto-acquired lease in consumeBatch() is passed to ack/release/fail AND released in finally.
 * - Handler leaving a raw PDO::beginTransaction() open triggers RuntimePoisonedException.
 * - claimBatch() requires a non-null WorkerLease and rejects open raw PDO transactions.
 * - Scope column is parameterized (default `scope_id`, zero hardcoded `company_id`).
 */
final class FencedConsumerLeaseAndRawPdoTxTest extends TestCase
{
    public function test_auto_acquired_lease_is_passed_to_settlement_and_released_in_finally(): void
    {
        $log = [];
        $pdo = new PDO('sqlite::memory:');
        $deliveryId = UuidV7::generate();
        $eventId = UuidV7::generate();
        $leaseToken = UuidV7::generate();

        $conn = $this->makeConsumerStubConnection($pdo, $log, $deliveryId, $eventId, $leaseToken, 'scope_id');

        $handledScopeId = null;
        $handler = new class($handledScopeId) implements ConsumerHandlerInterface
        {
            public function __construct(private ?string &$handledScopeId) {}

            public function consumerName(): string
            {
                return 'projection_worker';
            }

            public function handle(ConsumedDelivery $delivery): void
            {
                $this->handledScopeId = $delivery->envelope->scopeId;
            }
        };

        $consumer = new FencedConsumer();
        $res = $consumer->consumeBatch($conn, $handler, 'worker-1', 10);

        $this->assertSame(1, $res->claimedCount);
        $this->assertSame(1, $res->ackedCount);
        $this->assertSame(OutboxFixture::COMPANY_A, $handledScopeId);

        $acquireCall = $this->findCall($log, 'acquire_worker_lease_v1');
        $ackCall = $this->findCall($log, 'ack_delivery_v1');
        $releaseLeaseCall = $this->findCall($log, 'release_worker_lease_v1');

        $this->assertNotNull($acquireCall);
        $this->assertNotNull($ackCall);
        $this->assertNotNull($releaseLeaseCall, 'Auto-acquired worker lease MUST be released in finally.');

        // Verify ack_delivery_v1 received the auto-acquired leaseKey and fencingToken (7)
        $this->assertSame($acquireCall['bindings'][0], $ackCall['bindings'][3]);
        $this->assertSame(7, $ackCall['bindings'][4]);
        $this->assertSame($acquireCall['bindings'][0], $releaseLeaseCall['bindings'][0]);
        $this->assertSame(7, $releaseLeaseCall['bindings'][2]);
    }

    public function test_handler_leaving_raw_pdo_transaction_open_throws_runtime_poisoned_exception(): void
    {
        $log = [];
        $pdo = new PDO('sqlite::memory:');
        $conn = $this->makeConsumerStubConnection($pdo, $log, UuidV7::generate(), UuidV7::generate(), UuidV7::generate(), 'org_unit_id');

        $leakingHandler = new class($pdo) implements ConsumerHandlerInterface
        {
            public function __construct(private readonly PDO $pdo) {}

            public function consumerName(): string
            {
                return 'raw_tx_leaker';
            }

            public function handle(ConsumedDelivery $delivery): void
            {
                // Open raw PDO transaction bypassing Illuminate Connection::transactionLevel()
                $this->pdo->beginTransaction();
            }
        };

        $consumer = new FencedConsumer(scopeColumn: 'org_unit_id');
        try {
            $consumer->consumeBatch($conn, $leakingHandler, 'worker-raw', 10);
            $this->fail('Expected RuntimePoisonedException when handler leaves raw PDO transaction open.');
        } catch (RuntimePoisonedException $e) {
            $this->assertStringContainsString('open database transaction', $e->getMessage());
            $this->assertNull($this->findCall($log, 'ack_delivery_v1'));
            $this->assertNull(
                $this->findCall($log, 'release_worker_lease_v1'),
                'finally must NOT invoke release_worker_lease_v1 while raw PDO transaction is still open.',
            );
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public function test_claim_batch_requires_worker_lease_and_rejects_raw_pdo_transaction(): void
    {
        $method = new ReflectionMethod(FencedConsumer::class, 'claimBatch');
        $params = $method->getParameters();
        $leaseParam = $params[4];

        $this->assertSame('workerLease', $leaseParam->getName());
        $this->assertFalse($leaseParam->allowsNull(), 'claimBatch() must require a non-null WorkerLease.');
        $this->assertFalse($leaseParam->isOptional(), 'claimBatch() must not silently auto-acquire an unleasable WorkerLease.');

        $pdo = new PDO('sqlite::memory:');
        $log = [];
        $conn = $this->makeConsumerStubConnection($pdo, $log, UuidV7::generate(), UuidV7::generate(), UuidV7::generate(), 'scope_id');
        $lease = new WorkerLease('lease:k', 'worker-1', 1, 1, UuidV7::generate(), '2030-01-01 00:00:00+00');

        $pdo->beginTransaction();
        try {
            $this->expectException(OutboxIoInTransactionException::class);
            (new FencedConsumer())->claimBatch($conn, 'projection_worker', 'worker-1', 5, $lease);
        } finally {
            $pdo->rollBack();
        }
    }

    /**
     * @param  list<array{sql: string, bindings: list<mixed>}>  $log
     */
    private function makeConsumerStubConnection(
        PDO $pdo,
        array &$log,
        string $deliveryId,
        string $eventId,
        string $leaseToken,
        string $scopeColumn,
    ): Connection {
        return new class($pdo, $log, $deliveryId, $eventId, $leaseToken, $scopeColumn) extends Connection
        {
            /** @param list<array{sql: string, bindings: list<mixed>}> $log */
            public function __construct(
                PDO $pdo,
                private array &$log,
                private readonly string $deliveryId,
                private readonly string $eventId,
                private readonly string $leaseToken,
                private readonly string $scopeColumn,
            ) {
                parent::__construct($pdo, '', '', ['name' => 'consumer-unit']);
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $this->log[] = ['sql' => $query, 'bindings' => array_values($bindings)];

                if (str_contains($query, 'acquire_worker_lease_v1')) {
                    $row = new stdClass();
                    $row->lease_key = (string) $bindings[0];
                    $row->holder_id = (string) $bindings[1];
                    $row->fencing_token = 7;
                    $row->lease_version = 7;
                    $row->lease_token = UuidV7::generate();
                    $row->expires_at = '2030-01-01 00:00:00+00';

                    return $row;
                }

                if (str_contains($query, 'ack_delivery_v1')) {
                    $row = new stdClass();
                    $row->acked = true;

                    return $row;
                }

                if (str_contains($query, 'release_worker_lease_v1')) {
                    $row = new stdClass();
                    $row->released = true;

                    return $row;
                }

                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->log[] = ['sql' => $query, 'bindings' => array_values($bindings)];

                if (str_contains($query, 'claim_deliveries_v1')) {
                    $row = new stdClass();
                    $row->delivery_id = $this->deliveryId;
                    $row->delivery_created_at = '2026-11-30 10:00:00+00';
                    $row->event_id = $this->eventId;
                    $row->event_created_at = '2026-11-30 10:00:00+00';
                    $row->event_type = 'domain.item.updated';
                    $row->schema_version = 1;
                    $row->occurred_at = '2026-11-30T10:00:00+00:00';
                    $row->producer_cell = 'core';
                    $row->routing_scope = 'intra_account';
                    $row->account_id = OutboxFixture::ACCOUNT_A;
                    $row->{$this->scopeColumn} = OutboxFixture::COMPANY_A;
                    $row->origin_scope_type = 'scope';
                    $row->origin_scope_id = OutboxFixture::COMPANY_A;
                    $row->actor_type = 'human';
                    $row->actor_id = OutboxFixture::ACTOR_A;
                    $row->active_role_id = OutboxFixture::ROLE_A;
                    $row->stream_key = 'item:1';
                    $row->stream_seq = 1;
                    $row->revision = 1;
                    $row->payload_jcs = '{"ok":true}';
                    $row->payload_digest = 'jcs-sha256-v1:'.hash('sha256', '{"ok":true}');
                    $row->traceparent = OutboxFixture::TRACEPARENT;
                    $row->causation_id = null;
                    $row->correlation_id = null;
                    $row->attempts = 1;
                    $row->out_of_order_deferrals = 0;
                    $row->lease_token = $this->leaseToken;
                    $row->lease_expires_at = '2030-01-01 00:00:00+00';
                    $row->last_acked_seq = 0;
                    $row->min_other_active_seq = null;

                    return [$row];
                }

                return [];
            }
        };
    }

    /**
     * @param  list<array{sql: string, bindings: list<mixed>}>  $log
     * @return array{sql: string, bindings: list<mixed>}|null
     */
    private function findCall(array $log, string $needle): ?array
    {
        foreach ($log as $entry) {
            if (str_contains($entry['sql'], $needle)) {
                return $entry;
            }
        }

        return null;
    }
}
