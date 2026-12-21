<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Contracts;

use FlexCrm\Modules\Boards\Domain\Entities\BoardCardPosition;

interface BoardCardPositionRepository
{
    #[\NoDiscard]
    public function findCardPosition(string $boardId, string $entityType, string $entityId): ?BoardCardPosition;

    /**
     * Lists positioned cards ordered by `(column_id, rank_key COLLATE "C" ASC, entity_id ASC)`.
     *
     * @return list<BoardCardPosition>
     */
    #[\NoDiscard]
    public function listByBoard(string $boardId, ?string $columnId = null, ?string $sprintId = null, int $limit = 200): array;

    #[\NoDiscard]
    public function countByColumn(string $boardId, string $columnId): int;

    /**
     * Executes `$callback` inside a single local database transaction while holding row-level `FOR UPDATE`
     * fences on the sorted distinct `$columnIds` in `boards.board_columns`.
     * All board writers (card move, sprint batch plan, column rebalance) share this fence.
     *
     * @template T
     * @param list<string> $columnIds
     * @param callable(): T $callback
     * @return T
     */
    public function withColumnFence(string $boardId, array $columnIds, callable $callback): mixed;

    /**
     * @param (callable(): void)|null $beforeUpsertInTx Optional pre-mutation executed atomically in the same transaction
     */
    public function upsertPosition(BoardCardPosition $position, ?callable $beforeUpsertInTx = null): BoardCardPosition;

    /**
     * Assigns a batch of entities on a board to `$sprintId` (and optional `$targetColumnId`).
     *
     * @param list<array{entityType: string, entityId: string, rankKey: string}> $cards
     */
    public function assignSprintBatch(string $boardId, string $companyId, string $columnId, string $sprintId, array $cards): int;

    /**
     * Locks up to `$windowSize` (`<= 512`) cards in `$columnId` using `SELECT ... FOR UPDATE SKIP LOCKED`
     * and rewrites their `rank_key` values via `$rebalanceCallback`.
     *
     * @param callable(list<BoardCardPosition>, ?string, ?string): list<string> $rebalanceCallback
     * @return array{rebalancedCount: int, maxKeyLengthAfter: int}
     */
    public function rebalanceColumnWindowSkipLocked(
        string $boardId,
        string $columnId,
        int $windowSize,
        callable $rebalanceCallback,
        ?string $aroundRankKey = null,
    ): array;
}
