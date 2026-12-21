<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Database\TransactionState;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardPositionRepository;
use FlexCrm\Modules\Boards\Domain\Entities\BoardCardPosition;
use FlexCrm\Modules\Boards\Domain\Services\FractionalRankAllocator;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class PgBoardCardPositionRepository implements BoardCardPositionRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    #[\NoDiscard]
    public function findCardPosition(string $boardId, string $entityType, string $entityId): ?BoardCardPosition
    {
        $row = $this->connection()->selectOne(
            'SELECT * FROM boards.board_card_positions
             WHERE board_id = ?::uuid
               AND entity_type = ?
               AND entity_id = ?::uuid
             LIMIT 1',
            [$boardId, $entityType, $entityId],
        );

        return $row !== null ? $this->hydrate($row) : null;
    }

    #[\NoDiscard]
    public function listByBoard(string $boardId, ?string $columnId = null, ?string $sprintId = null, int $limit = 200): array
    {
        $clamped = max(1, min(512, $limit));
        $rows = $this->connection()->select(
            'SELECT * FROM boards.board_card_positions
             WHERE board_id = ?::uuid
               AND (?::uuid IS NULL OR column_id = ?::uuid)
               AND (?::uuid IS NULL OR sprint_id = ?::uuid)
             ORDER BY column_id ASC, rank_key COLLATE "C" ASC, entity_id ASC
             LIMIT ?',
            [$boardId, $columnId, $columnId, $sprintId, $sprintId, $clamped],
        );

        $positions = [];
        foreach ($rows as $row) {
            $positions[] = $this->hydrate($row);
        }

        return $positions;
    }

    /**
     * Projects candidate entities onto a `personal_plan` board using SQL `COALESCE(bcp.column_id, unplanned.id)`
     * so unpositioned tasks appear in `is_default_unplanned = true` without pre-materializing rows (`domains/03` §6.1).
     *
     * @param list<array{entity_type: string, entity_id: string}> $candidateEntities
     * @return list<array{entity_type: string, entity_id: string, column_id: string, rank_key: string, is_virtual_unplanned: bool}>
     */
    #[\NoDiscard]
    public function projectPersonalPlanCards(string $boardId, array $candidateEntities): array
    {
        if ($candidateEntities === []) {
            return [];
        }

        $candidatesJson = json_encode($candidateEntities, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $rows = $this->connection()->select(
            'SELECT
                cand.entity_type,
                cand.entity_id,
                COALESCE(bcp.column_id, unplanned.id) AS effective_column_id,
                COALESCE(bcp.rank_key, \'z\' COLLATE "C") AS effective_rank_key,
                (bcp.column_id IS NULL) AS is_virtual_unplanned
             FROM pg_catalog.jsonb_to_recordset(?::jsonb) AS cand(entity_type text, entity_id uuid)
             LEFT JOIN boards.board_card_positions bcp
                 ON bcp.board_id = ?::uuid
                AND bcp.entity_type = cand.entity_type
                AND bcp.entity_id = cand.entity_id
             LEFT JOIN LATERAL (
                 SELECT bc.id
                 FROM boards.board_columns bc
                 WHERE bc.board_id = ?::uuid
                   AND bc.is_default_unplanned = true
                 ORDER BY bc.rank_key COLLATE "C" ASC, bc.id ASC
                 LIMIT 1
             ) unplanned ON true
             WHERE COALESCE(bcp.column_id, unplanned.id) IS NOT NULL
             ORDER BY effective_column_id ASC, effective_rank_key COLLATE "C" ASC, cand.entity_id ASC',
            [$candidatesJson, $boardId, $boardId],
        );

        $projected = [];
        foreach ($rows as $row) {
            $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);
            $projected[] = [
                'entity_type' => (string) ($data['entity_type'] ?? ''),
                'entity_id' => (string) ($data['entity_id'] ?? ''),
                'column_id' => (string) ($data['effective_column_id'] ?? ''),
                'rank_key' => (string) ($data['effective_rank_key'] ?? 'z'),
                'is_virtual_unplanned' => (bool) ($data['is_virtual_unplanned'] ?? false),
            ];
        }

        return $projected;
    }

    #[\NoDiscard]
    public function countByColumn(string $boardId, string $columnId): int
    {
        $row = $this->connection()->selectOne(
            'SELECT COUNT(*)::integer AS cnt
             FROM boards.board_card_positions
             WHERE board_id = ?::uuid AND column_id = ?::uuid',
            [$boardId, $columnId],
        );
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : []);

        return (int) ($data['cnt'] ?? 0);
    }

    public function withColumnFence(string $boardId, array $columnIds, callable $callback): mixed
    {
        $unique = [];
        foreach ($columnIds as $id) {
            $trimmed = strtolower(trim($id));
            if ($trimmed !== '') {
                $unique[$trimmed] = $trimmed;
            }
        }
        $sortedIds = array_values($unique);
        sort($sortedIds, SORT_STRING);

        $conn = $this->connection();

        $work = static function (ConnectionInterface $tx) use ($boardId, $sortedIds, $callback): mixed {
            if ($sortedIds !== []) {
                $idsJson = json_encode($sortedIds, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $tx->select(
                    'SELECT id FROM boards.board_columns
                     WHERE board_id = ?::uuid
                       AND id IN (SELECT value::uuid FROM pg_catalog.jsonb_array_elements_text(?::jsonb))
                     ORDER BY id ASC
                     FOR UPDATE',
                    [$boardId, $idsJson],
                    false,
                );
            }

            return $callback();
        };

        return TransactionState::isOpen($conn)
            ? $work($conn)
            : $conn->transaction(static fn (ConnectionInterface $tx): mixed => $work($tx));
    }

    public function upsertPosition(BoardCardPosition $position, ?callable $beforeUpsertInTx = null): BoardCardPosition
    {
        $conn = $this->connection();

        $work = function (ConnectionInterface $tx) use ($position, $beforeUpsertInTx): BoardCardPosition {
            if ($beforeUpsertInTx !== null) {
                $beforeUpsertInTx();
            }

            $row = $tx->selectOne(
                'INSERT INTO boards.board_card_positions (
                    board_id, entity_type, entity_id, company_id, column_id, sprint_id, rank_key
                ) VALUES (
                    ?::uuid, ?, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?
                ) ON CONFLICT (board_id, entity_type, entity_id) DO UPDATE
                    SET column_id = EXCLUDED.column_id,
                        sprint_id = EXCLUDED.sprint_id,
                        rank_key = EXCLUDED.rank_key,
                        updated_at = pg_catalog.clock_timestamp()
                RETURNING *',
                [
                    $position->boardId,
                    $position->entityType,
                    $position->entityId,
                    $position->companyId,
                    $position->columnId,
                    $position->sprintId,
                    $position->rankKey,
                ],
                false,
            );

            return $row !== null ? $this->hydrate($row) : $position;
        };

        if ($beforeUpsertInTx === null || TransactionState::isOpen($conn)) {
            return $work($conn);
        }

        return $conn->transaction(static fn (ConnectionInterface $tx): BoardCardPosition => $work($tx));
    }

    public function assignSprintBatch(string $boardId, string $companyId, string $columnId, string $sprintId, array $cards): int
    {
        if ($cards === []) {
            return 0;
        }

        // One statement for the whole column membership. A per-card INSERT is an N+1 on sprint planning.
        // Deduplicate by (entity_type, entity_id) with last-write-wins so PostgreSQL ON CONFLICT DO UPDATE
        // never fails with "cannot affect row a second time" when the same card appears twice in one batch.
        $deduped = [];
        foreach ($cards as $card) {
            $key = $card['entityType']."\0".strtolower($card['entityId']);
            $deduped[$key] = [
                'entity_type' => $card['entityType'],
                'entity_id' => $card['entityId'],
                'rank_key' => $card['rankKey'],
            ];
        }
        $payload = array_values($deduped);
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $conn = $this->connection();

        $work = static function (ConnectionInterface $tx) use ($boardId, $companyId, $columnId, $sprintId, $json, $payload): int {
            $tx->select(
                'SELECT id FROM boards.board_columns
                 WHERE board_id = ?::uuid AND id = ?::uuid
                 FOR UPDATE',
                [$boardId, $columnId],
                false,
            );
            $tx->statement(
                'INSERT INTO boards.board_card_positions (
                    board_id, entity_type, entity_id, company_id, column_id, sprint_id, rank_key
                )
                SELECT
                    ?::uuid,
                    src.entity_type,
                    src.entity_id,
                    ?::uuid,
                    ?::uuid,
                    ?::uuid,
                    src.rank_key
                FROM pg_catalog.jsonb_to_recordset(?::jsonb) AS src(
                    entity_type text,
                    entity_id uuid,
                    rank_key text
                )
                ON CONFLICT (board_id, entity_type, entity_id) DO UPDATE
                    SET column_id = EXCLUDED.column_id,
                        sprint_id = EXCLUDED.sprint_id,
                        rank_key = EXCLUDED.rank_key,
                        updated_at = pg_catalog.clock_timestamp()',
                [$boardId, $companyId, $columnId, $sprintId, $json],
            );

            return count($payload);
        };

        return TransactionState::isOpen($conn)
            ? $work($conn)
            : $conn->transaction(static fn (ConnectionInterface $tx): int => $work($tx));
    }

    public function rebalanceColumnWindowSkipLocked(
        string $boardId,
        string $columnId,
        int $windowSize,
        callable $rebalanceCallback,
        ?string $aroundRankKey = null,
    ): array {
        $clampedWindow = max(1, min(FractionalRankAllocator::MAX_REBALANCE_WINDOW, $windowSize));
        $conn = $this->connection();

        $work = function (ConnectionInterface $tx) use ($boardId, $columnId, $clampedWindow, $rebalanceCallback, $aroundRankKey): array {
            $tx->select(
                'SELECT id FROM boards.board_columns
                 WHERE board_id = ?::uuid AND id = ?::uuid
                 FOR UPDATE',
                [$boardId, $columnId],
                false,
            );
            if ($aroundRankKey !== null && $aroundRankKey !== '') {
                $halfWindow = max(1, intdiv($clampedWindow, 2));
                $tailWindow = max(1, $clampedWindow - $halfWindow);
                $beforeRows = $tx->select(
                    'SELECT * FROM (
                        SELECT * FROM boards.board_card_positions
                        WHERE board_id = ?::uuid
                          AND column_id = ?::uuid
                          AND rank_key COLLATE "C" <= ? COLLATE "C"
                        ORDER BY rank_key COLLATE "C" DESC, entity_id DESC
                        LIMIT ?
                        FOR UPDATE SKIP LOCKED
                     ) sub
                     ORDER BY rank_key COLLATE "C" ASC, entity_id ASC',
                    [$boardId, $columnId, $aroundRankKey, $halfWindow],
                    false,
                );
                $afterRows = $tx->select(
                    'SELECT * FROM boards.board_card_positions
                     WHERE board_id = ?::uuid
                       AND column_id = ?::uuid
                       AND rank_key COLLATE "C" > ? COLLATE "C"
                     ORDER BY rank_key COLLATE "C" ASC, entity_id ASC
                     LIMIT ?
                     FOR UPDATE SKIP LOCKED',
                    [$boardId, $columnId, $aroundRankKey, $tailWindow],
                    false,
                );
                $rows = [...$beforeRows, ...$afterRows];
            } else {
                $rows = $tx->select(
                    'SELECT * FROM boards.board_card_positions
                     WHERE board_id = ?::uuid
                       AND column_id = ?::uuid
                     ORDER BY rank_key COLLATE "C" ASC, entity_id ASC
                     LIMIT ?
                     FOR UPDATE SKIP LOCKED',
                    [$boardId, $columnId, $clampedWindow],
                    false,
                );
            }

            $locked = [];
            foreach ($rows as $row) {
                $locked[] = $this->hydrate($row);
            }

            if ($locked === []) {
                return ['rebalancedCount' => 0, 'maxKeyLengthAfter' => 0];
            }

            $firstLocked = $locked[0];
            $lastLocked = $locked[array_key_last($locked)];

            // Ensure no concurrently locked row was skipped inside [$firstLocked .. $lastLocked]
            $spanRows = $tx->select(
                'SELECT entity_type, entity_id FROM boards.board_card_positions
                 WHERE board_id = ?::uuid
                   AND column_id = ?::uuid
                   AND (rank_key COLLATE "C", entity_id) >= (? COLLATE "C", ?::uuid)
                   AND (rank_key COLLATE "C", entity_id) <= (? COLLATE "C", ?::uuid)
                 ORDER BY rank_key COLLATE "C" ASC, entity_id ASC',
                [$boardId, $columnId, $firstLocked->rankKey, $firstLocked->entityId, $lastLocked->rankKey, $lastLocked->entityId],
                false,
            );
            if (count($spanRows) > count($locked)) {
                $contiguous = [];
                foreach ($spanRows as $idx => $spanRow) {
                    $spanData = $spanRow instanceof stdClass ? (array) $spanRow : (is_array($spanRow) ? $spanRow : (array) $spanRow);
                    $expected = $locked[$idx] ?? null;
                    if ($expected === null
                        || $expected->entityType !== (string) ($spanData['entity_type'] ?? '')
                        || $expected->entityId !== (string) ($spanData['entity_id'] ?? '')) {
                        break;
                    }
                    $contiguous[] = $expected;
                }
                $locked = $contiguous;
                if ($locked === []) {
                    return ['rebalancedCount' => 0, 'maxKeyLengthAfter' => 0];
                }
                $firstLocked = $locked[0];
                $lastLocked = $locked[array_key_last($locked)];
            }

            // Ensure boundary tie-groups are never split (UNIQUE(column_id, rank_key) is intentionally absent)
            $countByRank = static function (string $rankKey) use ($tx, $boardId, $columnId): int {
                $countRow = $tx->selectOne(
                    'SELECT COUNT(*)::integer AS cnt
                     FROM boards.board_card_positions
                     WHERE board_id = ?::uuid
                       AND column_id = ?::uuid
                       AND rank_key COLLATE "C" = ? COLLATE "C"',
                    [$boardId, $columnId, $rankKey],
                    false,
                );
                $countData = $countRow instanceof stdClass ? (array) $countRow : (is_array($countRow) ? $countRow : []);

                return (int) ($countData['cnt'] ?? 0);
            };

            $firstRank = $firstLocked->rankKey;
            $lockedFirstCount = 0;
            foreach ($locked as $item) {
                if ($item->rankKey !== $firstRank) {
                    break;
                }
                ++$lockedFirstCount;
            }
            if ($lockedFirstCount < $countByRank($firstRank)) {
                $locked = array_slice($locked, $lockedFirstCount);
            }

            if ($locked === []) {
                return ['rebalancedCount' => 0, 'maxKeyLengthAfter' => 0];
            }

            $lastRank = $locked[array_key_last($locked)]->rankKey;
            $lockedLastCount = 0;
            for ($i = count($locked) - 1; $i >= 0; --$i) {
                if ($locked[$i]->rankKey !== $lastRank) {
                    break;
                }
                ++$lockedLastCount;
            }
            if ($lockedLastCount < $countByRank($lastRank)) {
                $locked = array_slice($locked, 0, count($locked) - $lockedLastCount);
            }

            if ($locked === []) {
                return ['rebalancedCount' => 0, 'maxKeyLengthAfter' => 0];
            }

            $firstLocked = $locked[0];
            $lastLocked = $locked[array_key_last($locked)];

            $lowerNeighborRow = $tx->selectOne(
                'SELECT rank_key FROM boards.board_card_positions
                 WHERE board_id = ?::uuid
                   AND column_id = ?::uuid
                   AND rank_key COLLATE "C" < ? COLLATE "C"
                 ORDER BY rank_key COLLATE "C" DESC
                 LIMIT 1',
                [$boardId, $columnId, $firstLocked->rankKey],
                false,
            );
            $lowerData = $lowerNeighborRow instanceof stdClass ? (array) $lowerNeighborRow : (is_array($lowerNeighborRow) ? $lowerNeighborRow : []);
            $lowerExclusive = isset($lowerData['rank_key']) && is_string($lowerData['rank_key']) && $lowerData['rank_key'] !== ''
                ? $lowerData['rank_key']
                : null;

            $upperNeighborRow = $tx->selectOne(
                'SELECT rank_key FROM boards.board_card_positions
                 WHERE board_id = ?::uuid
                   AND column_id = ?::uuid
                   AND rank_key COLLATE "C" > ? COLLATE "C"
                 ORDER BY rank_key COLLATE "C" ASC
                 LIMIT 1',
                [$boardId, $columnId, $lastLocked->rankKey],
                false,
            );
            $upperData = $upperNeighborRow instanceof stdClass ? (array) $upperNeighborRow : (is_array($upperNeighborRow) ? $upperNeighborRow : []);
            $upperExclusive = isset($upperData['rank_key']) && is_string($upperData['rank_key']) && $upperData['rank_key'] !== ''
                ? $upperData['rank_key']
                : null;

            $newKeys = $rebalanceCallback($locked, $lowerExclusive, $upperExclusive);
            $maxLen = 0;

            foreach ($locked as $idx => $pos) {
                $newRank = $newKeys[$idx];
                $maxLen = max($maxLen, strlen($newRank));
                $tx->statement(
                    'UPDATE boards.board_card_positions
                     SET rank_key = ?,
                         updated_at = pg_catalog.clock_timestamp()
                     WHERE board_id = ?::uuid
                       AND entity_type = ?
                       AND entity_id = ?::uuid',
                    [$newRank, $pos->boardId, $pos->entityType, $pos->entityId],
                );
            }

            return [
                'rebalancedCount' => count($locked),
                'maxKeyLengthAfter' => $maxLen,
            ];
        };

        return TransactionState::isOpen($conn)
            ? $work($conn)
            : $conn->transaction(static fn (ConnectionInterface $tx): array => $work($tx));
    }

    private function hydrate(mixed $row): BoardCardPosition
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        return new BoardCardPosition(
            boardId: (string) ($data['board_id'] ?? ''),
            entityType: (string) ($data['entity_type'] ?? ''),
            entityId: (string) ($data['entity_id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            columnId: (string) ($data['column_id'] ?? ''),
            rankKey: (string) ($data['rank_key'] ?? 'U'),
            sprintId: isset($data['sprint_id']) && $data['sprint_id'] !== '' ? (string) $data['sprint_id'] : null,
            updatedAt: (string) ($data['updated_at'] ?? ''),
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
