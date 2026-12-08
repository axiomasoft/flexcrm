<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Application\Checklist\Ports\ChecklistRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Illuminate\Database\Query\Builder;

final readonly class PgChecklistRepository implements ChecklistRepository
{
    public function __construct(private ScopedDatabasePort $db) {}

    public function count(string $company, string $taskId): int
    {
        return $this->items($company, $taskId)->count();
    }

    public function add(string $company, string $taskId, string $title, int $position): string
    {
        $id = UuidV7::generate();
        $this->items($company, $taskId)->insert([
            'id' => $id, 'company_id' => $company, 'task_id' => $taskId, 'title' => $title, 'sort_order' => $position,
        ]);

        return $id;
    }

    public function toggle(string $company, string $taskId, string $itemId, string $actor, ?bool $completed): bool
    {
        $item = $this->items($company, $taskId)->where('id', $itemId);
        $previous = (clone $item)->value('is_completed');
        if (!is_bool($previous)) {
            throw new WireError('tsk_checklist_item_not_found', 404, 'Checklist item not found.');
        }
        $next = $completed ?? !$previous;
        if ($next !== $previous) {
            $item->update([
                'is_completed' => $next,
                'completed_by_user_id' => $next ? $actor : null,
                'completed_at' => $next ? $this->db->connection()->raw('pg_catalog.clock_timestamp()') : null,
            ]);
        }

        return $next;
    }

    public function remove(string $company, string $taskId, string $itemId): void
    {
        $this->items($company, $taskId)->where('id', $itemId)->delete();
    }

    private function items(string $company, string $taskId): Builder
    {
        $db = $this->db->connection();

        return $db->table(TaskTable::ChecklistItems->qualified($db))->where('company_id', $company)->where('task_id', $taskId);
    }
}
