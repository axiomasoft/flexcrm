<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Graph;

use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\Workflows\Domain\Expression\SafeExprAst;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;

final class GraphValidator
{
    private const array TYPES = [
        'start', 'end', 'reject', 'decision', 'fork', 'join', 'approval',
        'timer', 'wait_event', 'wait_callback', 'action',
    ];

    /** @param array<string,string> $variables @param callable(string): bool $roleExists @param list<string> $actions */
    public function validate(array $document, array $variables, callable $roleExists, array $actions): WorkflowGraph
    {
        // 1. Validate document shape, graph quotas, identities and edge endpoints.
        $nodes = $document['nodes'] ?? null;
        $edges = $document['edges'] ?? null;
        if (!is_array($nodes) || !array_is_list($nodes) || !is_array($edges) || !array_is_list($edges)) {
            throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_SHAPE');
        }
        $this->quota(count($nodes) > 100 || count($edges) > 200);
        $ids = $starts = $ends = [];
        foreach ($nodes as $node) {
            $id = $node['id'] ?? null;
            $type = $node['type'] ?? null;
            if (!self::identifier($id) || isset($ids[$id]) || !in_array($type, self::TYPES, true)) {
                throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_NODE');
            }
            $ids[$id] = true;
            if ($type === 'start') {
                $starts[] = $id;
            }
            if ($type === 'end') {
                $ends[] = $id;
            }
        }
        $incoming = array_fill_keys(array_keys($ids), 0);
        $seen = [];
        foreach ($edges as $edge) {
            $from = $edge['from'] ?? null;
            $to = $edge['to'] ?? null;
            if (!is_string($from) || !is_string($to) || !isset($ids[$from], $ids[$to]) || isset($seen[$from][$to])) {
                throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_EDGE');
            }
            $seen[$from][$to] = true;
            $incoming[$to]++;
        }
        // 2. Require exactly one start without inbound edges and a successful terminal.
        if (count($starts) !== 1 || $incoming[$starts[0]] !== 0 || $ends === []) {
            throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_TERMINALS');
        }
        $document['expression_schema'] = $variables;
        $graph = new WorkflowGraph($document);

        // 3. Reject dead ends and enforce the outgoing arity of each node type.
        $this->validateArity($graph);
        // 4. Reject cycles and enforce maximum path length, independent of edge order.
        $order = $this->topologicalOrder($graph, $incoming);
        // 5. Require reachability from the start, including successful completion.
        $this->validateReachability($graph, $order);
        // 6. Validate structured fork/join regions and branch quotas.
        $this->validateForks($graph, $order, $incoming);
        // 7. Validate every typed expression, including unreachable decision arms.
        $this->validateExpressions($graph, $variables);
        // 8–10. Validate approvers, bounded rework and supported node configuration.
        $rounds = $document['max_rework_rounds'] ?? 10;
        if (!is_int($rounds) || $rounds < 1 || $rounds > 25) {
            throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_REWORK');
        }
        foreach ($graph->nodes as $node) {
            $this->validateConfiguration($node, $roleExists, $actions);
        }

        return $graph;
    }

    private function validateArity(WorkflowGraph $graph): void
    {
        foreach ($graph->nodes as $id => $node) {
            $count = count($graph->outgoing[$id] ?? []);
            $type = $node['type'];
            $valid = match ($type) {
                'end', 'reject' => $count === 0,
                'decision', 'fork' => $count >= 2,
                default => $count === 1,
            };
            if (!$valid) {
                throw WorkflowsProblems::fromCode('WFL_GRAPH_DEAD_END');
            }
            $this->quota($type === 'fork' && $count > 10);
        }
    }

    private function topologicalOrder(WorkflowGraph $graph, array $incoming): array
    {
        $order = array_keys(array_filter($incoming, static fn (int $count): bool => $count === 0));
        $depth = [];
        for ($i = 0; $i < count($order); $i++) {
            $id = $order[$i];
            $this->quota(($depth[$id] ?? 1) > 30);
            foreach ($graph->outgoing[$id] ?? [] as $edge) {
                $to = $edge['to'];
                $depth[$to] = max($depth[$to] ?? 1, ($depth[$id] ?? 1) + 1);
                if (--$incoming[$to] === 0) {
                    $order[] = $to;
                }
            }
        }
        if (count($order) !== count($graph->nodes)) {
            throw WorkflowsProblems::fromCode('WFL_GRAPH_CYCLE');
        }

        return $order;
    }

    private function validateReachability(WorkflowGraph $graph, array $order): void
    {
        $reachable = [$graph->start => true];
        foreach ($order as $id) {
            if (!isset($reachable[$id])) {
                throw WorkflowsProblems::fromCode('WFL_GRAPH_UNREACHABLE');
            }
            foreach ($graph->outgoing[$id] ?? [] as $edge) {
                $reachable[$edge['to']] = true;
            }
        }
    }

    private function validateForks(WorkflowGraph $graph, array $order, array $incoming): void
    {
        $postdominators = $joinOwners = [];
        foreach (array_reverse($order) as $id) {
            $common = null;
            foreach ($graph->outgoing[$id] ?? [] as $edge) {
                $next = $postdominators[$edge['to']];
                $common = $common === null ? $next : array_intersect_key($common, $next);
            }
            $postdominators[$id] = [$id => true] + ($common ?? []);
        }
        foreach ($graph->nodes as $id => $node) {
            if ($node['type'] !== 'fork') {
                continue;
            }
            $join = $node['join'] ?? null;
            if (!is_string($join) || ($graph->nodes[$join]['type'] ?? null) !== 'join'
                || !isset($postdominators[$id][$join]) || isset($joinOwners[$join])) {
                throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_JOIN');
            }
            $joinOwners[$join] = true;
            $branchMembers = [$id => true];
            $joinInputs = 0;
            foreach ($graph->outgoing[$id] as $edge) {
                $queue = [$edge['to']];
                $visited = [];
                for ($i = 0; $i < count($queue); $i++) {
                    $cursor = $queue[$i];
                    if ($cursor === $join) {
                        $joinInputs++;
                        continue;
                    }
                    if (isset($visited[$cursor])) {
                        continue;
                    }
                    if (isset($branchMembers[$cursor])) {
                        throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_JOIN');
                    }
                    $visited[$cursor] = true;
                    foreach ($graph->outgoing[$cursor] as $next) {
                        $queue[] = $next['to'];
                    }
                }
                $branchMembers += $visited;
            }
            if ($joinInputs !== $incoming[$join]) {
                throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_JOIN');
            }
            foreach ($graph->outgoing as $from => $edges) {
                if (isset($branchMembers[$from])) {
                    continue;
                }
                foreach ($edges as $edge) {
                    if ($edge['to'] !== $id && isset($branchMembers[$edge['to']])) {
                        throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_JOIN');
                    }
                }
            }
        }
        foreach ($graph->nodes as $id => $node) {
            if ($node['type'] === 'join' && !isset($joinOwners[$id])) {
                throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_JOIN');
            }
        }
    }

    private function validateExpressions(WorkflowGraph $graph, array $variables): void
    {
        foreach ($graph->outgoing as $from => $edges) {
            $default = 0;
            foreach ($edges as $edge) {
                if (array_key_exists('when', $edge)) {
                    if ($graph->nodes[$from]['type'] !== 'decision') {
                        throw SafeExprAst::invalid();
                    }
                    SafeExprAst::parse($edge['when'], $variables);
                } else {
                    $default++;
                }
            }
            if ($graph->nodes[$from]['type'] === 'decision' && $default !== 1) {
                throw SafeExprAst::invalid();
            }
        }
        if (array_key_exists('filter', $graph->document)) {
            SafeExprAst::parse($graph->document['filter'], $variables);
        }
    }

    private function validateConfiguration(array $node, callable $roleExists, array $actions): void
    {
        switch ($node['type']) {
            case 'approval':
                ApprovalSpec::parse($node, $roleExists);
                break;
            case 'action':
                if (!in_array($node['action'] ?? null, $actions, true)) {
                    throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_ACTION');
                }
                break;
            case 'timer':
                $seconds = $node['delay_seconds'] ?? null;
                if (!is_int($seconds) || $seconds < 1 || $seconds > 31_536_000) {
                    throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_TIMER');
                }
                break;
            case 'wait_event':
            case 'wait_callback':
                if (!self::identifier($node['signal'] ?? null)) {
                    throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_SIGNAL');
                }
                break;
        }
    }

    public static function identifier(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 96
            && preg_match('/\A[a-zA-Z][a-zA-Z0-9_.:-]*\z/D', $value) === 1;
    }

    private function quota(bool $exceeded): void
    {
        if ($exceeded) {
            throw WorkflowsProblems::fromCode('wfl_graph_quota_exceeded');
        }
    }
}
