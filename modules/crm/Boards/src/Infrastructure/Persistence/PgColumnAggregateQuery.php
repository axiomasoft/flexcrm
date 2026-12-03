<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Boards\Domain\Contracts\ColumnAggregateCalculator;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Executes FLS-aware column aggregate totals (`visible_sum` + `masked_rows_count`)
 * using `SUM(CASE WHEN <fls_row_predicate> THEN amount_minor ELSE 0 END)` and
 * `COUNT(*) FILTER (WHERE NOT (<fls_row_predicate>))` (`domains/03` §6.3, `E5.4` §3.3.4).
 */
final readonly class PgColumnAggregateQuery implements ColumnAggregateCalculator
{
    /**
     * @param (Closure(): ?ConnectionInterface)|ConnectionInterface|null $db
     */
    public function __construct(
        private mixed $db = null,
    ) {}

    /**
     * @param list<array{column_id: string, amount_minor: int, fls_allowed: bool, entity_type?: string, entity_id?: string}> $cardRows
     * @return array<string, array{visible_sum_minor: int, masked_rows_count: int, total_rows_count: int}>
     */
    #[\NoDiscard]
    public function calculateByColumn(string $boardId, array $cardRows = []): array
    {
        $conn = $this->db instanceof Closure ? ($this->db)() : $this->db;
        if (! ($conn instanceof ConnectionInterface)) {
            return $this->aggregateInMemory($cardRows);
        }

        if ($cardRows === []) {
            $rows = $conn->select(
                'SELECT
                    bc.id AS column_id,
                    0::bigint AS visible_sum,
                    0::integer AS masked_rows_count,
                    COUNT(bcp.entity_id)::integer AS total_rows_count
                 FROM boards.board_columns bc
                 LEFT JOIN boards.board_card_positions bcp
                     ON bcp.board_id = bc.board_id AND bcp.column_id = bc.id
                 WHERE bc.board_id = ?::uuid
                 GROUP BY bc.id',
                [$boardId],
            );
        } else {
            $jsonPayload = json_encode($cardRows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $rows = $conn->select(
                'WITH input_rows AS (
                    SELECT
                        src.column_id,
                        src.entity_type,
                        src.entity_id,
                        COALESCE(src.amount_minor, 0) AS amount_minor,
                        COALESCE(src.fls_allowed, true) AS fls_allowed
                    FROM pg_catalog.jsonb_to_recordset(?::jsonb) AS src(
                        column_id uuid,
                        entity_type text,
                        entity_id uuid,
                        amount_minor bigint,
                        fls_allowed boolean
                    )
                ),
                resolved_cards AS (
                    SELECT
                        COALESCE(bcp.column_id, ir.column_id) AS column_id,
                        ir.amount_minor,
                        ir.fls_allowed
                    FROM input_rows ir
                    LEFT JOIN boards.board_card_positions bcp
                        ON bcp.board_id = ?::uuid
                       AND ir.entity_type IS NOT NULL
                       AND ir.entity_id IS NOT NULL
                       AND bcp.entity_type = ir.entity_type
                       AND bcp.entity_id = ir.entity_id
                )
                SELECT
                    bc.id AS column_id,
                    COALESCE(SUM(CASE WHEN rc.fls_allowed THEN rc.amount_minor ELSE 0 END), 0)::bigint AS visible_sum,
                    COUNT(rc.column_id) FILTER (WHERE NOT rc.fls_allowed)::integer AS masked_rows_count,
                    COUNT(rc.column_id)::integer AS total_rows_count
                FROM boards.board_columns bc
                LEFT JOIN resolved_cards rc
                    ON rc.column_id = bc.id
                WHERE bc.board_id = ?::uuid
                GROUP BY bc.id',
                [$jsonPayload, $boardId, $boardId],
            );
        }

        $totals = [];
        foreach ($rows as $row) {
            $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);
            $colId = (string) ($data['column_id'] ?? '');
            if ($colId === '') {
                continue;
            }
            $totals[$colId] = [
                'visible_sum_minor' => (int) ($data['visible_sum'] ?? 0),
                'masked_rows_count' => (int) ($data['masked_rows_count'] ?? 0),
                'total_rows_count' => (int) ($data['total_rows_count'] ?? 0),
            ];
        }

        return $totals;
    }

    /**
     * @param list<array{column_id: string, amount_minor: int, fls_allowed: bool}> $cardRows
     * @return array<string, array{visible_sum_minor: int, masked_rows_count: int, total_rows_count: int}>
     */
    private function aggregateInMemory(array $cardRows): array
    {
        $totals = [];
        foreach ($cardRows as $row) {
            $colId = $row['column_id'];
            if (! isset($totals[$colId])) {
                $totals[$colId] = [
                    'visible_sum_minor' => 0,
                    'masked_rows_count' => 0,
                    'total_rows_count' => 0,
                ];
            }
            ++$totals[$colId]['total_rows_count'];
            if ($row['fls_allowed']) {
                $totals[$colId]['visible_sum_minor'] += $row['amount_minor'];
            } else {
                ++$totals[$colId]['masked_rows_count'];
            }
        }

        return $totals;
    }
}
