<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Application\Template\Ports\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\StoredTaskTemplate;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Illuminate\Database\Query\Builder;

final readonly class PgTaskTemplateRepository implements TaskTemplateRepository
{
    public function __construct(private ScopedDatabasePort $db) {}

    public function find(string $company, string $id, bool $lock = false): array
    {
        $query = $this->templates($company)->where('id', $id)->whereNull('archived_at');
        $row = ($lock ? $query->lockForUpdate() : $query)->first(['id', 'title', 'author_id', 'version']);
        if ($row === null) {
            throw TaskRuleViolation::notFound('tsk_template_not_found', 'Task template not found.');
        }

        return ['id' => $row->id, 'title' => $row->title, 'author_id' => $row->author_id, 'version' => (int) $row->version];
    }

    public function tree(string $company, string $id): TaskTemplateTree
    {
        $header = $this->templates($company)->where('id', $id)->whereNull('archived_at')
            ->first();
        if ($header === null) {
            throw TaskRuleViolation::notFound('tsk_template_not_found', 'Task template not found.');
        }

        $stored = StoredTaskTemplate::header((array) $header);
        $bySuccessor = [];
        foreach ($stored->edges as $edge) {
            $bySuccessor[$edge['to']][] = [
                'predecessor_node_key' => $edge['from'],
                'dependency_type' => $edge['dependency_type'] ?? 'FS',
                'lag_minutes' => $edge['lag_work_minutes'] ?? 0,
            ];
        }

        $usesWorkdayOffsets = null;
        $nodes = [];
        $rows = $this->children($company)->where('template_id', $id)->orderBy('node_key')->limit(101)->get();
        foreach ($rows as $row) {
            [$meta, $dependencies] = $stored->child($row->intra_dependencies_json, $usesWorkdayOffsets);
            $usesWorkdayOffsets = $meta !== null;
            $nodes[] = array_replace((array) $row, [
                'intra_dependencies_json' => [...$dependencies, ...($bySuccessor[$row->node_key] ?? [])],
            ]);
            unset($bySuccessor[$row->node_key]);
        }
        if ($bySuccessor !== []) {
            throw TaskRuleViolation::invalidInput('A persisted template dependency references a missing node.', 'validation_failed');
        }

        return new TaskTemplateTree($nodes, usesWorkdayOffsets: $usesWorkdayOffsets ?? false);
    }

    public function create(string $company, string $actor, string $title, TaskTemplateTree $tree): string
    {
        self::assertMinuteOffsetTree($tree);
        $id = $this->templates($company)->insertGetId(['company_id' => $company, 'author_id' => $actor, 'title' => $title]);
        $this->insertChildren($company, $id, $tree);

        return $id;
    }

    public function replace(string $company, string $id, string $title, TaskTemplateTree $tree): void
    {
        self::assertMinuteOffsetTree($tree);
        $locked = $this->find($company, $id, lock: true);
        self::assertMinuteOffsetTree($this->tree($company, $locked['id']));

        $this->templates($company)->where('id', $id)->increment('version', 1, ['title' => $title]);
        $this->children($company)->where('template_id', $id)->delete();
        $this->insertChildren($company, $id, $tree);
    }

    public function archive(string $company, string $id): void
    {
        $this->templates($company)->where('id', $id)->update(['archived_at' => $this->db->connection()->raw('pg_catalog.clock_timestamp()')]);
    }

    public function setTaskStart(string $company, string $id, string $startAt): void
    {
        $db = $this->db->connection();
        $db->table(TaskTable::Tasks->qualified($db))
            ->where('company_id', $company)->where('id', $id)->update(['planned_start_at' => $startAt]);
    }

    private static function assertMinuteOffsetTree(TaskTemplateTree $tree): void
    {
        if ($tree->usesWorkdayOffsets) {
            throw TaskRuleViolation::conflict('tsk_template_incompatible_format', 'This operation cannot save templates with workday offsets or role bindings.');
        }
    }

    private function insertChildren(string $company, string $id, TaskTemplateTree $tree): void
    {
        $rows = [];
        foreach ($tree->nodes as $node) {
            $row = $node->fields();
            $row['intra_dependencies_json'] = json_encode($node->dependencies, JSON_THROW_ON_ERROR);
            $rows[] = ['company_id' => $company, 'template_id' => $id] + $row;
        }
        $this->children($company)->insert($rows);
    }

    private function templates(string $company): Builder
    {
        $db = $this->db->connection();

        return $db->table(TaskTable::Templates->qualified($db))->where('company_id', $company);
    }

    private function children(string $company): Builder
    {
        $db = $this->db->connection();

        return $db->table(TaskTable::TemplateChildren->qualified($db))->where('company_id', $company);
    }
}
