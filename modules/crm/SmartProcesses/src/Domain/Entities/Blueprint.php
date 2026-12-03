<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Reusable blueprint (`task_template` or `project_template`) with role bindings,
 * acyclic DAG edges, optional RRULE recurrence, and work-day relative offsets.
 */
final readonly class Blueprint
{
    public const string KIND_TASK_TEMPLATE = 'task_template';

    public const string KIND_PROJECT_TEMPLATE = 'project_template';

    /** @var list<string> */
    public const array ALLOWED_KINDS = [
        self::KIND_TASK_TEMPLATE,
        self::KIND_PROJECT_TEMPLATE,
    ];

    /**
     * @param array<string, mixed> $spec
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $blueprintKind,
        public string $title,
        public array $spec,
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
        if (! in_array($blueprintKind, self::ALLOWED_KINDS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_blueprint_kind',
                detail: sprintf('Blueprint kind "%s" must be one of: %s.', $blueprintKind, implode(', ', self::ALLOWED_KINDS)),
            );
        }

        $titleLen = mb_strlen(trim($title), 'UTF-8');
        if ($titleLen < 1 || $titleLen > 120) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_blueprint_title',
                detail: 'Blueprint title must contain between 1 and 120 characters.',
            );
        }

        self::assertValidSpec($spec);
    }

    /**
     * @param array{id: string, company_id: string, blueprint_kind: string, title: string, spec: array<string, mixed>, created_at: string, updated_at: string} $row
     */
    #[\NoDiscard]
    public static function fromRow(array $row): self
    {
        return new self(
            id: $row['id'],
            companyId: $row['company_id'],
            blueprintKind: $row['blueprint_kind'],
            title: $row['title'],
            spec: $row['spec'],
            createdAt: $row['created_at'],
            updatedAt: $row['updated_at'],
        );
    }

    /**
     * @return array{id: string, company_id: string, blueprint_kind: string, title: string, spec: array<string, mixed>, created_at: string, updated_at: string}
     */
    #[\NoDiscard]
    public function toRow(): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->companyId,
            'blueprint_kind' => $this->blueprintKind,
            'title' => $this->title,
            'spec' => $this->spec,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }

    /**
     * @param array<string, mixed> $spec
     */
    private static function assertValidSpec(array $spec): void
    {
        $tasks = $spec['tasks'] ?? [];
        if (! is_array($tasks) || ! array_is_list($tasks)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_blueprint_spec',
                detail: 'Blueprint spec.tasks must be a list of task template items.',
            );
        }

        $nodeKeys = [];
        foreach ($tasks as $idx => $task) {
            if (! is_array($task)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_blueprint_spec',
                    detail: sprintf('Blueprint spec.tasks[%d] must be an object.', $idx),
                );
            }
            $key = $task['key'] ?? null;
            $title = $task['title'] ?? null;
            if (! is_string($key) || trim($key) === '' || ! is_string($title) || trim($title) === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_blueprint_spec',
                    detail: sprintf('Blueprint spec.tasks[%d] requires non-empty string key and title.', $idx),
                );
            }
            if (isset($nodeKeys[$key])) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.duplicate_blueprint_task_key',
                    detail: sprintf('Duplicate blueprint task key "%s".', $key),
                );
            }
            $nodeKeys[$key] = true;

            $offset = $task['relativeOffset'] ?? 0;
            if (! is_int($offset) || $offset < 0 || $offset > 3650) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_blueprint_offset',
                    detail: sprintf('Blueprint task "%s" relativeOffset must be an integer within 0..3650.', $key),
                );
            }
        }

        $edges = $spec['dag_edges'] ?? [];
        if (! is_array($edges) || ! array_is_list($edges)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_blueprint_spec',
                detail: 'Blueprint spec.dag_edges must be a list.',
            );
        }

        /** @var array<string, list<string>> $adj */
        $adj = [];
        /** @var array<string, int> $inDegree */
        $inDegree = [];
        foreach (array_keys($nodeKeys) as $k) {
            $adj[$k] = [];
            $inDegree[$k] = 0;
        }

        foreach ($edges as $edge) {
            if (! is_array($edge) || ! is_string($edge['from'] ?? null) || ! is_string($edge['to'] ?? null)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_blueprint_spec',
                    detail: 'Each entry in spec.dag_edges must contain string "from" and "to" keys.',
                );
            }
            $from = $edge['from'];
            $to = $edge['to'];
            if (! isset($nodeKeys[$from]) || ! isset($nodeKeys[$to])) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_blueprint_dag',
                    detail: sprintf('DAG edge "%s -> %s" references an unknown task key.', $from, $to),
                );
            }
            if ($from === $to) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.cyclic_blueprint_dag',
                    detail: sprintf('Self-loop detected in blueprint DAG on task "%s".', $from),
                );
            }
            $adj[$from][] = $to;
            ++$inDegree[$to];
        }

        // Kahn's topological sort to prove DAG acyclicity
        $queue = [];
        foreach ($inDegree as $node => $deg) {
            if ($deg === 0) {
                $queue[] = $node;
            }
        }
        $visited = 0;
        while ($queue !== []) {
            $curr = array_shift($queue);
            ++$visited;
            foreach ($adj[$curr] as $next) {
                --$inDegree[$next];
                if ($inDegree[$next] === 0) {
                    $queue[] = $next;
                }
            }
        }

        if ($visited !== count($nodeKeys)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.cyclic_blueprint_dag',
                detail: 'Blueprint spec.dag_edges contains a cycle.',
            );
        }

        if (isset($spec['recurrence_rrule']) && $spec['recurrence_rrule'] !== null) {
            if (! is_string($spec['recurrence_rrule']) || preg_match('/\AFREQ=(DAILY|WEEKLY|MONTHLY|YEARLY)\b/', $spec['recurrence_rrule']) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_recurrence_rrule',
                    detail: 'Blueprint recurrence_rrule must be a valid RFC 5545 RRULE starting with FREQ=.',
                );
            }
        }
    }
}
