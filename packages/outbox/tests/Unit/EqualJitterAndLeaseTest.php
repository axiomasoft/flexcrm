<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Unit;

use Illuminate\Database\ConnectionInterface;
use FlexChassis\Outbox\Consumer\ConsumerDiagnosticsReader;
use FlexChassis\Outbox\Consumer\EqualJitterBackoff;
use FlexChassis\Outbox\Consumer\WorkerLeaseManager;
use PHPUnit\Framework\TestCase;
use stdClass;

final class EqualJitterAndLeaseTest extends TestCase
{
    public function test_equal_jitter_backoff_always_stays_within_half_to_full_bound(): void
    {
        for ($attempt = 1; $attempt <= 12; $attempt++) {
            $expectedBound = min(3_600_000, 2_000 * (1 << min($attempt - 1, 30)));
            $expectedHalf = intdiv($expectedBound, 2);

            $minVal = EqualJitterBackoff::forDeliveryRetry($attempt, static fn (int $min, int $max): int => $min);
            $maxVal = EqualJitterBackoff::forDeliveryRetry($attempt, static fn (int $min, int $max): int => $max);

            $this->assertSame($expectedHalf, $minVal);
            $this->assertSame($expectedBound, $maxVal);
        }

        for ($f = 1; $f <= 10; $f++) {
            $quarantineMs = EqualJitterBackoff::forQuarantine($f);
            $this->assertLessThanOrEqual(300_000, $quarantineMs);
            $this->assertGreaterThan(0, $quarantineMs);
        }
    }

    public function test_sql_fence_predicate_uses_clock_timestamp_and_zero_advisory_locks(): void
    {
        $predicate = WorkerLeaseManager::sqlFencePredicate('integration');

        $this->assertStringContainsString('clock_timestamp()', $predicate);
        $this->assertStringContainsString('fencing_token', $predicate);
        $this->assertStringNotContainsString('advisory_lock', $predicate);
    }

    public function test_consumer_diagnostics_never_returns_503_on_queue_lag_alone(): void
    {
        $laggingConn = $this->createStub(ConnectionInterface::class);
        $laggingConn->method('selectOne')->willReturnCallback(static function (string $query): mixed {
            if (str_contains($query, 'consumer_diagnostics_v1')) {
                $row = new stdClass();
                $row->unpublished_events_count = 1500;
                $row->pending_deliveries_count = 42000;
                $row->leased_deliveries_count = 50;
                $row->dead_letter_deliveries_count = 12;
                $row->pending_intents_count = 8;
                $row->uncertain_intents_count = 2;
                $row->oldest_pending_age_ms = 900_000;
                $row->total_out_of_order_deferrals = 31;

                return $row;
            }

            return null;
        });

        $reader = new ConsumerDiagnosticsReader();
        $diag = $reader->read($laggingConn);

        $this->assertTrue($diag->isReady());
        $this->assertSame(200, $diag->readyStatusCode());
        $this->assertSame(42000, $diag->pendingDeliveriesCount);
        $this->assertSame(900_000, $diag->oldestPendingAgeMs);

        $brokenConn = $this->createStub(ConnectionInterface::class);
        $brokenConn->method('selectOne')->willThrowException(new \RuntimeException('DB connection refused'));

        $down = $reader->read($brokenConn);
        $this->assertFalse($down->isReady());
        $this->assertSame(503, $down->readyStatusCode());
    }
}
