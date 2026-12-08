<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Outbox\Writer\OutboxWriter;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/TasksCorePostgresTestCase.php';

#[Group('pg-integration')]
final class OrderedCrmPublicationTest extends TasksCorePostgresTestCase
{
    public function testFirstDeliveryAndEveryCommittedUpdateAreAcknowledgedInOrder(): void
    {
        $writer = new OutboxWriter();
        $consumer = 'workflows.auto_core_updated';
        $createdConsumer = 'workflows.auto_core_created';
        $aggregate = 'entity:urn:flex:entity:tasks.task:'.UuidV7::generate();
        $publish = function (PostgresConnection $db, string $kind, string $subscriber, bool $ordered = true, ?string $account = null) use ($writer, $aggregate): string {
            $event = $writer->buildEnvelope(UuidV7::generate(), $kind, 'crm', 'intra_account', $account ?? $this->account,
                $this->company, 'company', $this->company, 'human', $this->actor, $this->roleId, $aggregate, 1, 1,
                '00-'.str_repeat('1', 32).'-'.str_repeat('2', 16).'-00', []);
            return $writer->write($db, $event, [$subscriber], assignOrderingSequence: $ordered)->eventId;
        };
        $consume = function (string $subscriber): array {
            $handler = new class($subscriber) implements ConsumerHandlerInterface {
                public array $seen = [];
                public function __construct(private string $subscriber) {}
                public function consumerName(): string { return $this->subscriber; }
                public function handle(ConsumedDelivery $delivery): void
                {
                    $this->seen[] = [$delivery->envelope->eventId, $delivery->envelope->orderingKey, $delivery->envelope->orderingSeq];
                }
            };
            $result = (new FencedConsumer())->consumeBatch($this->worker, $handler, 'ordered-publication-test', 50);
            self::assertSame(0, $result->deferredCount);
            self::assertSame(0, $result->failedCount);
            self::assertSame(count($handler->seen), $result->ackedCount);
            return $handler->seen;
        };
        $legacy = $this->tenantTx($this->runtime, fn ($db) => $publish($db, 'core.entity.updated.v1', $consumer, false));
        self::assertSame([[$legacy, $aggregate, 1]], $consume($consumer));
        $created = $this->tenantTx($this->runtime, fn ($db) => $publish($db, 'core.entity.created.v1', $createdConsumer));
        [$delivery] = $consume($createdConsumer);
        self::assertSame([$created, 1], [$delivery[0], $delivery[2]]);

        $first = $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($publish, $consumer): string {
            $id = $publish($db, 'core.entity.updated.v1', $consumer);
            $contender = $this->freshRuntime();
            try {
                $this->tenantTx($contender, fn ($other) => $publish($other, 'core.entity.updated.v1', $consumer));
                self::fail('A second publisher acquired the same uncommitted stream.');
            } catch (QueryException $error) {
                self::assertSame('55P03', $error->getCode());
            }
            return $id;
        });
        $this->assertSqlState('42501', fn () => $this->tenantTx($this->runtime,
            fn ($db) => $publish($db, 'core.entity.updated.v1', $consumer, account: UuidV7::generate())));
        $this->assertSqlState('23514', fn () => $this->tenantTx($this->runtime, fn ($db) => $db->scalar(<<<'SQL'
            SELECT integration.publish_ordered_event_v1(?, 'crm', 'intra_account', 'core.entity.updated.v1', ?, NULL,
                ?, ?, 'company', ?, 'human', ?, ?, 1, '{}', 'invalid_digest', '00-11111111111111111111111111111111-2222222222222222-00',
                NULL, NULL, NULL, '{}', ARRAY['workflows.auto_core_updated'], 1)
            SQL, [UuidV7::generate(), $aggregate, $this->account, $this->company, $this->company, $this->actor, $this->roleId], false)));
        $this->assertSqlState('42501', fn () => $this->runtime->statement('UPDATE integration.ordered_event_streams SET last_sequence = 99'));
        try {
            $this->tenantTx($this->runtime, function ($db) use ($publish, $consumer): void {
                $publish($db, 'core.entity.updated.v1', $consumer);
                throw new \RuntimeException('Abort this business transaction.');
            });
        } catch (\RuntimeException $error) {
            self::assertSame('Abort this business transaction.', $error->getMessage());
        }
        $second = $this->tenantTx($this->runtime, fn ($db) => $publish($db, 'core.entity.updated.v1', $consumer));
        $third = $this->tenantTx($this->runtime, fn ($db) => $publish($db, 'core.entity.updated.v1', $consumer));
        $seen = $consume($consumer);
        self::assertSame([$first, $second, $third], array_column($seen, 0));
        self::assertSame([1, 2, 3], array_column($seen, 2));
        self::assertCount(1, array_unique(array_column($seen, 1)));
        self::assertNotSame($aggregate, $seen[0][1]);
        self::assertNotSame($delivery[1], $seen[0][1]);
        self::assertSame(1, $this->admin->table('integration.consumer_stream_cursors')->where('consumer_name', $consumer)->where('stream_key', $aggregate)->value('last_acked_seq'));
        self::assertSame(3, $this->admin->table('integration.consumer_stream_cursors')->where('consumer_name', $consumer)->where('stream_key', $seen[0][1])->value('last_acked_seq'));
    }
}
