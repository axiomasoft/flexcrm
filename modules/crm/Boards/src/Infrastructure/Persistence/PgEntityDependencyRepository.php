<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Boards\Domain\Contracts\EntityDependencyRepository;
use FlexCrm\Modules\Boards\Domain\Entities\EntityDependency;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class PgEntityDependencyRepository implements EntityDependencyRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    #[\NoDiscard]
    public function listCompanyGraph(string $companyId): array
    {
        $rows = $this->connection()->select(
            'SELECT * FROM boards.entity_dependencies
             WHERE company_id = ?::uuid
             ORDER BY created_at ASC, id ASC',
            [$companyId],
        );

        $edges = [];
        foreach ($rows as $row) {
            $edges[] = $this->hydrate($row);
        }

        return $edges;
    }

    public function upsertDependency(EntityDependency $dependency): EntityDependency
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO boards.entity_dependencies (
                id, company_id, predecessor_type, predecessor_id,
                successor_type, successor_id, dep_type, lag_work_minutes
            ) VALUES (
                ?::uuid, ?::uuid, ?, ?::uuid,
                ?, ?::uuid, ?, ?
            ) ON CONFLICT (company_id, predecessor_type, predecessor_id, successor_type, successor_id, dep_type)
            DO UPDATE SET lag_work_minutes = EXCLUDED.lag_work_minutes
            RETURNING *',
            [
                $dependency->id,
                $dependency->companyId,
                $dependency->predecessorType,
                $dependency->predecessorId,
                $dependency->successorType,
                $dependency->successorId,
                $dependency->depType,
                $dependency->lagWorkMinutes,
            ],
            false,
        );

        return $row !== null ? $this->hydrate($row) : $dependency;
    }

    private function hydrate(object|array $row): EntityDependency
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        return new EntityDependency(
            id: (string) ($data['id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            predecessorType: (string) ($data['predecessor_type'] ?? ''),
            predecessorId: (string) ($data['predecessor_id'] ?? ''),
            successorType: (string) ($data['successor_type'] ?? ''),
            successorId: (string) ($data['successor_id'] ?? ''),
            depType: (string) ($data['dep_type'] ?? 'FS'),
            lagWorkMinutes: (int) ($data['lag_work_minutes'] ?? 0),
            createdAt: (string) ($data['created_at'] ?? ''),
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
