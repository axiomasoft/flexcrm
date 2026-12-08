<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Entities;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Task blueprint / template supporting `roleBinding`, `dag_edges`, `recurrence_rrule`, and `relativeOffset`.
 *
 * @phpstan-type TemplateNode array{
 *     node_key: string,
 *     title: string,
 *     parent_node_key?: ?string,
 *     role_slot?: ?string,
 *     relative_offset_workdays?: int,
 *     relative_start_offset_min?: int,
 *     relative_due_offset_min?: int,
 *     calendar_mode?: string,
 *     estimated_seconds?: int,
 *     requires_acceptance?: bool
 * }
 */
final readonly class TaskTemplate
{
    /**
     * @param list<TemplateNode> $nodes
     * @param array<string, string> $roleBindings Map of role_slot => default user UUID
     * @param list<array{from: string, to: string, dependency_type?: string, lag_work_minutes?: int}> $dagEdges
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $title,
        public string $authorUserId,
        public array $nodes,
        public array $roleBindings = [],
        public array $dagEdges = [],
        public ?string $recurrenceRrule = null,
        public int $version = 1,
        public ?DateTimeImmutable $archivedAt = null,
        public bool $usesMinuteOffsets = false,
    ) {}

    /** @return list<TemplateNode> */
    #[\NoDiscard]
    public function nodesParentFirst(): array
    {
        $keys = [];
        $children = [];
        $ordered = [];
        foreach ($this->nodes as $node) {
            $key = $node['node_key'];
            if ($key === '' || isset($keys[$key])) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'tasks.invalid_template',
                    detail: 'Template nodes require unique, non-empty keys.',
                );
            }
            $keys[$key] = true;
            $parent = $node['parent_node_key'] ?? null;
            if ($parent === null) {
                $ordered[] = $node;
            } else {
                $children[$parent][] = $node;
            }
        }

        for ($i = 0; $i < count($ordered); ++$i) {
            foreach ($children[$ordered[$i]['node_key']] ?? [] as $child) {
                $ordered[] = $child;
            }
        }
        if (count($ordered) !== count($this->nodes)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_template',
                detail: 'Each template parent must exist and its hierarchy must be acyclic.',
            );
        }

        return $ordered;
    }
}
