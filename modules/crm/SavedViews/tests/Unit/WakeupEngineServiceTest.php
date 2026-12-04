<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexCrm\Modules\SavedViews\Application\Services\WakeupEngineService;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupIntent;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupIntentHandler;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupTransport;
use FlexCrm\Modules\SavedViews\Infrastructure\Security\ExternalIoTransactionBoundaryGuard;
use FlexCrm\Modules\SavedViews\Infrastructure\Wakeup\OutboxRedisWakeupTransport;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WakeupEngineServiceTest extends TestCase
{
    public function test_dispatches_generic_wakeup_without_tasks_coupling(): void
    {
        /** @var list<array{dispatch_id: string, account_id: string, company_id: string, intent: WakeupIntent}> $published */
        $published = [];

        $transport = new class($published) implements WakeupTransport {
            /** @var list<array{dispatch_id: string, account_id: string, company_id: string, intent: WakeupIntent}> */
            private array $log;

            /** @param list<array{dispatch_id: string, account_id: string, company_id: string, intent: WakeupIntent}> $log */
            public function __construct(array &$log)
            {
                $this->log = &$log;
            }

            public function publish(WakeupIntent $intent, string $accountId, string $companyId, string $dispatchId): void
            {
                $this->log[] = [
                    'dispatch_id' => $dispatchId,
                    'account_id' => $accountId,
                    'company_id' => $companyId,
                    'intent' => $intent,
                ];
            }

            public function readBatch(string $streamKey, ?string $cursor, int $batchSize): array
            {
                return [
                    'items' => array_map(
                        static fn (array $entry): array => [
                            'dispatch_id' => $entry['dispatch_id'],
                            'company_id' => $entry['company_id'],
                            'intent' => $entry['intent'],
                        ],
                        $this->log,
                    ),
                    'next_cursor' => (string) count($this->log),
                ];
            }
        };

        $txDepth = 0;
        $db = $this->makeConnection($txDepth);
        /** @var list<array{dispatch_id: string, wakeup_type: string}> $delivered */
        $delivered = [];
        $handler = new class($delivered) implements WakeupIntentHandler {
            /** @var list<array{dispatch_id: string, wakeup_type: string}> */
            private array $deliveredRef;

            /** @param list<array{dispatch_id: string, wakeup_type: string}> $delivered */
            public function __construct(array &$delivered)
            {
                $this->deliveredRef = &$delivered;
            }

            public function supports(string $wakeupType): bool
            {
                return true;
            }

            public function handle(WakeupIntent $intent, string $dispatchId, OperationContext $ctx): void
            {
                $this->deliveredRef[] = ['dispatch_id' => $dispatchId, 'wakeup_type' => $intent->wakeupType];
            }
        };

        $engine = new WakeupEngineService(
            transport: $transport,
            txGuard: new ExternalIoTransactionBoundaryGuard($db),
            handlers: [$handler],
        );

        $companyId = '0194f3a0-0102-7000-8000-000000000002';
        $ctx = $this->makeContext($companyId);
        $dueAt = new DateTimeImmutable('2026-12-03T15:00:00Z', new DateTimeZone('UTC'));

        $intents = [
            new WakeupIntent(
                entity: EntityRef::of('sales.deal', '0194f3a0-1001-7000-8000-000000000011'),
                wakeupType: 'sales.rotten_check',
                dedupeKey: 'deal:0194f3a0-1001',
                dueAt: $dueAt,
                payload: ['threshold_hours' => 48],
            ),
            new WakeupIntent(
                entity: EntityRef::of('sp.contract', '0194f3a0-1002-7000-8000-000000000012'),
                wakeupType: 'sp.sla_breach',
                dedupeKey: 'contract:0194f3a0-1002',
                dueAt: $dueAt,
                payload: ['stage' => 'legal_review'],
            ),
            new WakeupIntent(
                entity: EntityRef::of('tasks.task', '0194f3a0-1003-7000-8000-000000000013'),
                wakeupType: 'tasks.due_reminder',
                dedupeKey: 'task:0194f3a0-1003',
                dueAt: $dueAt,
                payload: ['offset_minutes' => 30],
            ),
        ];

        $ids = $engine->dispatchBatch($intents, $ctx);
        self::assertCount(3, $ids);
        self::assertCount(3, $published);
        self::assertSame('sales.deal', $published[0]['intent']->entity->type->value);
        self::assertSame('sp.contract', $published[1]['intent']->entity->type->value);
        self::assertSame('tasks.task', $published[2]['intent']->entity->type->value);

        $cursorBatch = $engine->dispatchFromCursor('{wakeup:acc}:stream', '0', 10, $ctx);
        self::assertSame(3, $cursorBatch['dispatched']);
        // Verify dispatchFromCursor delivered to handlers and did NOT republish back to transport
        self::assertCount(3, $published);
        self::assertCount(3, $delivered);
    }

    public function test_redis_stream_transport_is_lazy_and_reads_via_xrange(): void
    {
        $redisFactoryCalled = 0;
        $stream = [];
        $seq = 0;

        $redisDriver = new class($stream, $seq) {
            /** @var array<string, array<string, array<string, string>>> */
            private array $streamRef;

            private int $seqRef;

            /** @param array<string, array<string, array<string, string>>> $stream */
            public function __construct(array &$stream, int &$seq)
            {
                $this->streamRef = &$stream;
                $this->seqRef = &$seq;
            }

            /** @param array<string, string> $fields */
            public function xadd(string $key, string $id, array $fields): string
            {
                ++$this->seqRef;
                $entryId = sprintf('170000000000%d-0', $this->seqRef);
                $this->streamRef[$key][$entryId] = $fields;

                return $entryId;
            }

            /** @return array<string, array<string, string>> */
            public function xrange(string $key, string $start, string $end, int $count): array
            {
                $all = $this->streamRef[$key] ?? [];
                $exclusiveAfter = str_starts_with($start, '(') ? substr($start, 1) : null;
                $result = [];
                foreach ($all as $entryId => $fields) {
                    if ($exclusiveAfter !== null && strcmp($entryId, $exclusiveAfter) <= 0) {
                        continue;
                    }
                    $result[$entryId] = $fields;
                    if (count($result) >= $count) {
                        break;
                    }
                }

                return $result;
            }
        };

        $transport = new OutboxRedisWakeupTransport(
            redis: static function () use (&$redisFactoryCalled, $redisDriver): object {
                ++$redisFactoryCalled;

                return $redisDriver;
            },
        );

        self::assertSame(0, $redisFactoryCalled);

        $accountId = '0194f3a0-0101-7000-8000-000000000001';
        $companyId = '0194f3a0-0102-7000-8000-000000000002';
        $dueAt = new DateTimeImmutable('2026-12-03T15:00:00Z', new DateTimeZone('UTC'));

        $transport->publish(
            new WakeupIntent(
                entity: EntityRef::of('sales.deal', '0194f3a0-1001-7000-8000-000000000011'),
                wakeupType: 'sales.rotten_check',
                dedupeKey: 'deal:1',
                dueAt: $dueAt,
            ),
            $accountId,
            $companyId,
            '0194f3a0-2001-7000-8000-000000000001',
        );
        $transport->publish(
            new WakeupIntent(
                entity: EntityRef::of('tasks.task', '0194f3a0-1002-7000-8000-000000000012'),
                wakeupType: 'tasks.due_reminder',
                dedupeKey: 'task:2',
                dueAt: $dueAt,
            ),
            $accountId,
            $companyId,
            '0194f3a0-2002-7000-8000-000000000002',
        );

        self::assertGreaterThan(0, $redisFactoryCalled);

        $streamKey = OutboxRedisWakeupTransport::streamKey($accountId);
        $page1 = $transport->readBatch($streamKey, null, 1);
        self::assertCount(1, $page1['items']);
        self::assertSame('1700000000001-0', $page1['next_cursor']);

        $page2 = $transport->readBatch($streamKey, $page1['next_cursor'], 10);
        self::assertCount(1, $page2['items']);
        self::assertSame('1700000000002-0', $page2['next_cursor']);
        self::assertSame('tasks.due_reminder', $page2['items'][0]['intent']->wakeupType);

        $page3 = $transport->readBatch($streamKey, $page2['next_cursor'], 10);
        self::assertCount(0, $page3['items']);
        self::assertSame('1700000000002-0', $page3['next_cursor']);
    }

    public function test_throws_if_called_inside_open_pg_transaction(): void
    {
        $transport = new class implements WakeupTransport {
            public function publish(WakeupIntent $intent, string $accountId, string $companyId, string $dispatchId): void {}

            public function readBatch(string $streamKey, ?string $cursor, int $batchSize): array
            {
                return ['items' => [], 'next_cursor' => null];
            }
        };

        $txDepth = 1;
        $db = $this->makeConnection($txDepth);
        $engine = new WakeupEngineService(
            transport: $transport,
            txGuard: static function (string $sink) use ($db): void {
                ExternalIoGuard::assertOutsideTransaction($db, $sink);
            },
        );

        $ctx = $this->makeContext('0194f3a0-0102-7000-8000-000000000002');
        $intent = new WakeupIntent(
            entity: EntityRef::of('sales.deal', '0194f3a0-1001-7000-8000-000000000011'),
            wakeupType: 'sales.rotten_check',
            dedupeKey: 'deal:tx-test',
            dueAt: new DateTimeImmutable('2026-12-03T15:00:00Z', new DateTimeZone('UTC')),
        );

        try {
            $ignored = $engine->dispatch($intent, $ctx);
            unset($ignored);
            self::fail('Expected ExternalIoGuard RuntimeException inside open DB transaction (S04).');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('S04 violation', $e->getMessage());
        }
    }

    private function makeContext(string $companyId): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString('0194f3a0-0101-7000-8000-000000000001'),
            activeCompanyId: UuidV7::fromString($companyId),
            companyMode: 'scoped',
            visibleCompanyIds: [$companyId],
            actorUserId: UuidV7::fromString('0194f3a0-0103-7000-8000-000000000003'),
            activeRoleId: UuidV7::fromString('0194f3a0-0104-7000-8000-000000000004'),
            orgScopeLtree: 'hq.sales',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-0105-7000-8000-000000000005'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }

    private function makeConnection(int &$txDepth): ConnectionInterface
    {
        return new class($txDepth) implements ConnectionInterface {
            private int $depthRef;

            public function __construct(int &$txDepth)
            {
                $this->depthRef = &$txDepth;
            }

            public function table($table, $as = null)
            {
                throw new RuntimeException('Unused.');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                return true;
            }

            public function update($query, $bindings = []): int
            {
                return 0;
            }

            public function delete($query, $bindings = []): int
            {
                return 0;
            }

            public function statement($query, $bindings = []): bool
            {
                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                return 0;
            }

            public function unprepared($query): bool
            {
                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                return $callback($this);
            }

            public function beginTransaction(): void
            {
                ++$this->depthRef;
            }

            public function commit(): void
            {
                $this->depthRef = max(0, $this->depthRef - 1);
            }

            public function rollBack($toLevel = null): void
            {
                $this->depthRef = 0;
            }

            public function transactionLevel(): int
            {
                return $this->depthRef;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }

            public function getDatabaseName(): string
            {
                return 'acc_test';
            }
        };
    }
}
