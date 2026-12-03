<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardColumnRepository;
use FlexCrm\Modules\Boards\Domain\Entities\BoardColumn;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class PgBoardColumnRepository implements BoardColumnRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    #[\NoDiscard]
    public function listByBoard(string $boardId): array
    {
        $rows = $this->connection()->select(
            'SELECT * FROM boards.board_columns
             WHERE board_id = ?::uuid
             ORDER BY rank_key COLLATE "C" ASC, id ASC',
            [$boardId],
        );

        $columns = [];
        foreach ($rows as $row) {
            $columns[] = $this->hydrate($row);
        }

        return $columns;
    }

    #[\NoDiscard]
    public function findById(string $boardId, string $columnId): ?BoardColumn
    {
        $row = $this->connection()->selectOne(
            'SELECT * FROM boards.board_columns
             WHERE board_id = ?::uuid AND id = ?::uuid
             LIMIT 1',
            [$boardId, $columnId],
        );

        return $row !== null ? $this->hydrate($row) : null;
    }

    public function saveBoardColumns(string $boardId, array $columns): array
    {
        $conn = $this->connection();

        $work = function (ConnectionInterface $tx) use ($boardId, $columns): array {
            $saved = [];
            foreach ($columns as $col) {
                if ($col->boardId !== $boardId) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'boards.column_board_mismatch',
                        sprintf('Board column "%s" belongs to board "%s", not "%s".', $col->id, $col->boardId, $boardId),
                        context: [
                            'board_id' => $boardId,
                            'column_board_id' => $col->boardId,
                            'column_id' => $col->id,
                        ],
                    );
                }

                $autoJson = json_encode($col->autoMutations, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $row = $tx->selectOne(
                    'INSERT INTO boards.board_columns (
                        id, board_id, company_id, linked_stage_id, title, rank_key,
                        wip_limit_soft, wip_limit_hard, is_default_unplanned, is_terminal_done, auto_mutations
                    ) VALUES (
                        ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?,
                        ?, ?, ?, ?, ?::jsonb
                    ) ON CONFLICT (id) DO UPDATE
                        SET linked_stage_id = EXCLUDED.linked_stage_id,
                            title = EXCLUDED.title,
                            rank_key = EXCLUDED.rank_key,
                            wip_limit_soft = EXCLUDED.wip_limit_soft,
                            wip_limit_hard = EXCLUDED.wip_limit_hard,
                            is_default_unplanned = EXCLUDED.is_default_unplanned,
                            is_terminal_done = EXCLUDED.is_terminal_done,
                            auto_mutations = EXCLUDED.auto_mutations,
                            updated_at = pg_catalog.clock_timestamp()
                        WHERE boards.board_columns.board_id = EXCLUDED.board_id
                    RETURNING *',
                    [
                        $col->id,
                        $col->boardId,
                        $col->companyId,
                        $col->linkedStageId,
                        $col->title,
                        $col->rankKey,
                        $col->wipLimitSoft,
                        $col->wipLimitHard,
                        $col->isDefaultUnplanned,
                        $col->isTerminalDone,
                        $autoJson,
                    ],
                    false,
                );
                if ($row === null) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'boards.column_board_mismatch',
                        sprintf('Board column "%s" belongs to a different board than "%s".', $col->id, $col->boardId),
                        context: [
                            'board_id' => $col->boardId,
                            'column_id' => $col->id,
                        ],
                    );
                }
                $saved[] = $this->hydrate($row);
            }

            usort(
                $saved,
                static fn (BoardColumn $a, BoardColumn $b): int => [$a->rankKey, $a->id] <=> [$b->rankKey, $b->id],
            );

            return $saved;
        };

        return TransactionState::isOpen($conn)
            ? $work($conn)
            : $conn->transaction(static fn (ConnectionInterface $tx): array => $work($tx));
    }

    private function hydrate(mixed $row): BoardColumn
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);
        $rawAuto = $data['auto_mutations'] ?? '[]';
        $autoMutations = [];
        if (is_array($rawAuto) && array_is_list($rawAuto)) {
            /** @var list<array<string, mixed>> $autoMutations */
            $autoMutations = $rawAuto;
        } elseif (is_string($rawAuto) && $rawAuto !== '') {
            $decoded = json_decode($rawAuto, true);
            if (is_array($decoded) && array_is_list($decoded)) {
                /** @var list<array<string, mixed>> $autoMutations */
                $autoMutations = $decoded;
            }
        }

        return new BoardColumn(
            id: (string) ($data['id'] ?? ''),
            boardId: (string) ($data['board_id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            title: (string) ($data['title'] ?? ''),
            rankKey: (string) ($data['rank_key'] ?? 'U'),
            linkedStageId: isset($data['linked_stage_id']) && $data['linked_stage_id'] !== '' ? (string) $data['linked_stage_id'] : null,
            wipLimitSoft: isset($data['wip_limit_soft']) ? (int) $data['wip_limit_soft'] : null,
            wipLimitHard: isset($data['wip_limit_hard']) ? (int) $data['wip_limit_hard'] : null,
            isDefaultUnplanned: (bool) ($data['is_default_unplanned'] ?? false),
            isTerminalDone: (bool) ($data['is_terminal_done'] ?? false),
            autoMutations: $autoMutations,
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
