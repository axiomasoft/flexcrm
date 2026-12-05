<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Outbox\Contracts\EventPublisherInterface;
use FlexCrm\Modules\Billing\Domain\Events\SubledgerJournalReadyV1;
use FlexCrm\Modules\Billing\Infrastructure\Outbox\SubledgerToAiFinaOutboxPublisher;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

final class SubledgerJournalProofTest extends TestCase
{
    public function test_publish_returns_the_stored_digest_not_the_caller_event_id(): void
    {
        $hash = null;
        $db = $this->connection(static function () use (&$hash): mixed {
            return ['id' => 'stored-journal', 'payload_sha256' => $hash];
        }, static function (array $bindings) use (&$hash): void {
            foreach ($bindings as $binding) {
                if (is_string($binding) && preg_match('/\A[0-9a-f]{64}\z/', $binding) === 1) {
                    $hash = $binding;
                }
            }
        });
        $result = (new SubledgerToAiFinaOutboxPublisher($db))->publish($this->event(), 1);

        self::assertSame('stored-journal', $result['event_id']);
        self::assertSame($hash, $result['payload_sha256']);
        self::assertNotSame('event-1', $result['event_id']);
    }

    public function test_missing_or_different_journal_proof_fails_closed_before_chassis_publish(): void
    {
        $db = $this->connection(static fn (): mixed => null);
        $publisher = $this->createMock(EventPublisherInterface::class);
        $publisher->expects($this->never())->method('publish');

        try {
            (new SubledgerToAiFinaOutboxPublisher($db, $publisher))->publish($this->event(), 1);
            self::fail('A missing subledger row was treated as published.');
        } catch (DomainProblem $missing) {
            self::assertSame('billing.subledger_journal_unproven', $missing->errorCode);
            self::assertSame(409, $missing->httpStatus());
        }

        $db = $this->connection(static fn (): mixed => (object) [
            'id' => 'stored-journal',
            'payload_sha256' => str_repeat('ab', 32),
        ]);
        $publisher = $this->createMock(EventPublisherInterface::class);
        $publisher->expects($this->never())->method('publish');

        try {
            (new SubledgerToAiFinaOutboxPublisher($db, $publisher))->publish($this->event(), 1);
            self::fail('A different stored money digest was accepted.');
        } catch (DomainProblem $mismatch) {
            self::assertSame('billing.subledger_journal_unproven', $mismatch->errorCode);
        }
    }

    private function connection(\Closure $row, ?\Closure $onInsert = null): ConnectionInterface
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(1);
        $db->method('statement')->willReturnCallback(static function (string $query, array $bindings = []) use ($onInsert): bool {
            if ($onInsert !== null) {
                $onInsert($bindings);
            }

            return true;
        });
        $db->method('selectOne')->willReturnCallback(static fn (): mixed => $row());

        return $db;
    }

    private function event(): SubledgerJournalReadyV1
    {
        return new SubledgerJournalReadyV1(
            eventId: 'event-1',
            accountId: 'account-1',
            sellerRef: 'flexcrm',
            environment: 'live',
            invoiceId: 'invoice-1',
            operationId: 'operation-1',
            currency: 'RUB',
            totalNetMinor: 100,
            totalVatMinor: 22,
            totalGrossMinor: 122,
            ratableOverPeriodLines: [],
            uponConsumptionLines: [],
            documentType: 'upd_503_status_1',
            occurredAt: new DateTimeImmutable('2026-12-03T12:00:00Z'),
        );
    }
}
