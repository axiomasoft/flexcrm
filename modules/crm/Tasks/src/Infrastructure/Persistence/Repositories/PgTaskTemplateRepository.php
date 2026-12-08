<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Application\Template\Ports\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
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

        $edges = json_decode($header->dag_edges_json ?? '[]', true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($edges) || !array_is_list($edges)) {
            throw self::invalidStoredDependencies();
        }
        $bySuccessor = [];
        foreach ($edges as $edge) {
            if (!is_array($edge) || !is_string($edge['to'] ?? null) || !is_string($edge['from'] ?? null)) {
                throw self::invalidStoredDependencies();
            }
            $bySuccessor[$edge['to']][] = [
                'predecessor_node_key' => $edge['from'],
                'dependency_type' => $edge['dependency_type'] ?? 'FS',
                'lag_minutes' => $edge['lag_work_minutes'] ?? 0,
            ];
        }

        $usesWorkdayOffsets = $edges !== [] || isset($header->recurrence_rrule)
            || json_decode($header->role_bindings_json ?? '{}', true, 16, JSON_THROW_ON_ERROR) !== [];
        $nodes = [];
        $rows = $this->children($company)->where('template_id', $id)->orderBy('node_key')->limit(101)->get();
        foreach ($rows as $row) {
            $entries = json_decode($row->intra_dependencies_json, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($entries) || !array_is_list($entries)) {
                throw self::invalidStoredDependencies();
            }
            $dependencies = [];
            foreach ($entries as $entry) {
                if (is_array($entry) && ($entry['kind'] ?? null) === 'node_meta') {
                    $usesWorkdayOffsets = true;
                    continue;
                }
                if (is_array($entry) && array_key_exists('kind', $entry)) {
                    throw self::invalidStoredDependencies();
                }
                $dependencies[] = $entry;
            }
            $nodes[] = array_replace((array) $row, [
                'intra_dependencies_json' => [...$dependencies, ...($bySuccessor[$row->node_key] ?? [])],
            ]);
            unset($bySuccessor[$row->node_key]);
        }
        if ($bySuccessor !== []) {
            throw self::invalidStoredDependencies();
        }

        return new TaskTemplateTree($nodes, usesWorkdayOffsets: $usesWorkdayOffsets);
    }

    private static function invalidStoredDependencies(): TaskRuleViolation
    {
        return TaskRuleViolation::invalidInput('Invalid persisted template dependencies.', 'validation_failed');
    }

    public function create(string $company, string $actor, string $title, TaskTemplateTree $tree): string
    {
        $id = $this->templates($company)->insertGetId(['company_id' => $company, 'author_id' => $actor, 'title' => $title]);
        $this->insertChildren($company, $id, $tree);

        return $id;
    }

    public function replace(string $company, string $id, string $title, TaskTemplateTree $tree): void
    {
        $locked = $this->find($company, $id, lock: true);
        if ($this->tree($company, $locked['id'])->usesWorkdayOffsets) {
            throw TaskRuleViolation::conflict('tsk_template_incompatible_format', 'This operation cannot replace templates persisted with workday offsets or role bindings.');
        }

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
