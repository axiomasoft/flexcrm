<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Tests\Unit;

use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgBoardCardPositionRepository;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

final class PgBoardCardPositionAssignSprintBatchTest extends TestCase
{
    private const string BOARD_ID = '0194f3a0-8000-7000-8000-000000000001';

    private const string COMPANY_ID = '0194f3a0-7102-7000-8000-000000000002';

    private const string COLUMN_ID = '0194f3a0-8200-7000-8000-0000000000aa';

    private const string SPRINT_ID = '0194f3a0-8300-7000-8000-000000000001';

    private const string ENTITY_A = '0194f3a0-8100-7000-8000-000000000001';

    private const string ENTITY_B = '0194f3a0-8100-7000-8000-000000000002';

    public function test_assign_sprint_batch_upserts_every_card_in_one_statement(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('transactionLevel')->willReturn(1);
        $connection->expects(self::once())
            ->method('statement')
            ->with(
                self::callback(static function (string $sql): bool {
                    return str_contains($sql, 'FROM pg_catalog.jsonb_to_recordset(?::jsonb)')
                        && str_contains($sql, 'ON CONFLICT (board_id, entity_type, entity_id) DO UPDATE')
                        && substr_count($sql, 'INSERT INTO') === 1
                        && ! str_contains($sql, 'VALUES');
                }),
                self::callback(function (array $bindings): bool {
                    if ($bindings[0] !== self::BOARD_ID
                        || $bindings[1] !== self::COMPANY_ID
                        || $bindings[2] !== self::COLUMN_ID
                        || $bindings[3] !== self::SPRINT_ID
                        || ! is_string($bindings[4])) {
                        return false;
                    }

                    $json = json_decode($bindings[4], true, 512, JSON_THROW_ON_ERROR);

                    return $json === [
                        ['entity_type' => 'sp.work_item', 'entity_id' => self::ENTITY_A, 'rank_key' => 'V'],
                        ['entity_type' => 'sp.work_item', 'entity_id' => self::ENTITY_B, 'rank_key' => 'W'],
                    ];
                }),
            )
            ->willReturn(true);

        $assigned = (new PgBoardCardPositionRepository($connection))->assignSprintBatch(
            self::BOARD_ID,
            self::COMPANY_ID,
            self::COLUMN_ID,
            self::SPRINT_ID,
            [
                ['entityType' => 'sp.work_item', 'entityId' => self::ENTITY_A, 'rankKey' => 'V'],
                ['entityType' => 'sp.work_item', 'entityId' => self::ENTITY_B, 'rankKey' => 'W'],
            ],
        );

        self::assertSame(2, $assigned);
    }

    public function test_assign_sprint_batch_does_not_query_without_cards(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects(self::never())->method('statement');
        $connection->expects(self::never())->method('transaction');

        $assigned = (new PgBoardCardPositionRepository($connection))->assignSprintBatch(
            self::BOARD_ID,
            self::COMPANY_ID,
            self::COLUMN_ID,
            self::SPRINT_ID,
            [],
        );

        self::assertSame(0, $assigned);
    }

    public function test_assign_sprint_batch_deduplicates_repeated_cards_with_last_write_wins(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('transactionLevel')->willReturn(1);
        $connection->expects(self::once())
            ->method('statement')
            ->with(
                self::anything(),
                self::callback(function (array $bindings): bool {
                    $json = json_decode((string) $bindings[4], true, 512, JSON_THROW_ON_ERROR);

                    return $json === [
                        ['entity_type' => 'sp.work_item', 'entity_id' => self::ENTITY_A, 'rank_key' => 'Z'],
                        ['entity_type' => 'sp.work_item', 'entity_id' => self::ENTITY_B, 'rank_key' => 'W'],
                    ];
                }),
            )
            ->willReturn(true);

        $assigned = (new PgBoardCardPositionRepository($connection))->assignSprintBatch(
            self::BOARD_ID,
            self::COMPANY_ID,
            self::COLUMN_ID,
            self::SPRINT_ID,
            [
                ['entityType' => 'sp.work_item', 'entityId' => self::ENTITY_A, 'rankKey' => 'V'],
                ['entityType' => 'sp.work_item', 'entityId' => self::ENTITY_B, 'rankKey' => 'W'],
                ['entityType' => 'sp.work_item', 'entityId' => self::ENTITY_A, 'rankKey' => 'Z'],
            ],
        );

        self::assertSame(2, $assigned);
    }
}
