<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Template;

use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

final readonly class TaskTemplateTree
{
    /** @var list<TemplateNode> */
    public array $nodes;

    /** @param list<array<string, mixed>> $input */
    public function __construct(array $input, public bool $usesWorkdayOffsets = false)
    {
        if (count($input) < 1 || count($input) > 100) {
            throw self::bounds();
        }
        $nodes = $children = [];
        foreach ($input as $row) {
            $node = TemplateNode::fromArray($row);
            if (isset($nodes[$node->key])) {
                throw self::bounds();
            }
            $nodes[$node->key] = $node;
            $children[$node->parentKey ?? ''][] = $node;
        }

        $queue = $children[''] ?? [];
        if (count($queue) !== 1) {
            throw self::bounds();
        }
        $ordered = [];
        $depth = 0;
        while ($queue !== []) {
            if (++$depth > 5) {
                throw self::bounds();
            }
            $next = [];
            foreach ($queue as $node) {
                $ordered[] = $node;
                array_push($next, ...($children[$node->key] ?? []));
            }
            $queue = $next;
        }
        if (count($ordered) !== count($nodes)) {
            throw self::bounds();
        }

        self::assertAcyclic($nodes);
        $this->nodes = $ordered;
    }

    public function edgeCount(): int
    {
        return array_sum(array_map(static fn (TemplateNode $node): int => count($node->dependencies), $this->nodes));
    }

    /** @param array<string, TemplateNode> $nodes */
    private static function assertAcyclic(array $nodes): void
    {
        $outgoing = $indegree = $ready = [];
        foreach ($nodes as $node) {
            $indegree[$node->key] = count($node->dependencies);
            if ($indegree[$node->key] === 0) {
                $ready[] = $node->key;
            }
            foreach ($node->dependencies as $edge) {
                $from = $edge['predecessor_node_key'];
                if (!isset($nodes[$from])) {
                    throw TaskRuleViolation::invalidInput('An intra-template dependency references a missing node.', 'validation_failed');
                }
                $outgoing[$from][] = $node->key;
            }
        }
        $visited = 0;
        while ($ready !== []) {
            $key = array_pop($ready);
            $visited++;
            foreach ($outgoing[$key] ?? [] as $successor) {
                if (--$indegree[$successor] === 0) {
                    $ready[] = $successor;
                }
            }
        }
        if ($visited !== count($nodes)) {
            throw TaskRuleViolation::invalidInput('The template dependencies contain a cycle.', 'tsk_dependency_cycle_detected');
        }
    }

    private static function bounds(): TaskRuleViolation
    {
        return TaskRuleViolation::invalidInput('A template needs one connected tree with at most 100 nodes and five levels.', 'tsk_template_bounds');
    }
}
