<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Services;

use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Illuminate\Database\ConnectionInterface;

/**
 * Validates workflow DAG acyclicity and size bounds (`depth <= 64`, `nodes <= 200`),
 * supporting PG 19 `WITH RECURSIVE ... CYCLE` verification and deterministic in-memory checks.
 */
final readonly class DagAcyclicityValidator
{
    public const int MAX_DEPTH = 64;

    public const int MAX_NODES = 200;

    public function __construct(
        private ?ConnectionInterface $db = null,
    ) {}

    /**
     * @param array{nodes?: list<array<string, mixed>>, edges?: list<array<string, mixed>>} $graph
     * @return array{node_count: int, edge_count: int, max_depth: int, topological_order: list<string>}
     */
    #[\NoDiscard]
    public function validate(array $graph): array
    {
        $nodes = $graph['nodes'] ?? null;
        $edges = $graph['edges'] ?? null;
        if (! is_array($nodes) || ! array_is_list($nodes) || ! is_array($edges) || ! array_is_list($edges)) {
            throw WorkflowsProblems::fromCode('dag_invalid', 422, 'Workflow graph must contain list fields "nodes" and "edges".');
        }

        $nodeCount = count($nodes);
        if ($nodeCount === 0 || $nodeCount > self::MAX_NODES) {
            throw WorkflowsProblems::fromCode(
                'dag_invalid',
                422,
                sprintf('Workflow DAG node count (%d) must be within 1..%d.', $nodeCount, self::MAX_NODES),
            );
        }

        $nodeIds = [];
        $starts = [];
        $ends = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                throw WorkflowsProblems::fromCode('dag_invalid', 422, 'Each DAG node must be an object.');
            }
            $id = $node['id'] ?? null;
            $type = $node['type'] ?? null;
            if (! is_string($id) || $id === '' || isset($nodeIds[$id]) || ! is_string($type) || $type === '') {
                throw WorkflowsProblems::fromCode('dag_invalid', 422, 'DAG nodes must have unique non-empty id and type.');
            }
            $nodeIds[$id] = $type;
            if ($type === 'start') {
                $starts[] = $id;
            }
            if ($type === 'end') {
                $ends[] = $id;
            }
        }

        if (count($starts) !== 1 || $ends === []) {
            throw WorkflowsProblems::fromCode('dag_invalid', 422, 'DAG must have exactly one "start" node and at least one "end" node.');
        }

        $incoming = array_fill_keys(array_keys($nodeIds), 0);
        /** @var array<string, list<string>> $adj */
        $adj = array_fill_keys(array_keys($nodeIds), []);
        $seenEdges = [];

        foreach ($edges as $edge) {
            if (! is_array($edge)) {
                throw WorkflowsProblems::fromCode('dag_invalid', 422, 'Each DAG edge must be an object.');
            }
            $from = $edge['from'] ?? null;
            $to = $edge['to'] ?? null;
            if (! is_string($from) || ! is_string($to) || ! isset($nodeIds[$from], $nodeIds[$to])) {
                throw WorkflowsProblems::fromCode('dag_invalid', 422, 'DAG edge references unknown node.');
            }
            if ($from === $to || isset($seenEdges[$from][$to])) {
                throw WorkflowsProblems::fromCode('dag_invalid', 422, 'Self-loops and duplicate edges are forbidden in DAG.');
            }
            $seenEdges[$from][$to] = true;
            $adj[$from][] = $to;
            ++$incoming[$to];
        }

        if ($this->db !== null) {
            $this->assertPgRecursiveCycleFree($edges);
        }

        $queue = [];
        $depth = [];
        foreach ($incoming as $id => $deg) {
            if ($deg === 0) {
                $queue[] = $id;
                $depth[$id] = 1;
            }
        }

        $order = [];
        $maxDepth = 0;
        for ($i = 0; $i < count($queue); ++$i) {
            $current = $queue[$i];
            $order[] = $current;
            $currentDepth = $depth[$current];
            $maxDepth = max($maxDepth, $currentDepth);
            if ($currentDepth > self::MAX_DEPTH) {
                throw WorkflowsProblems::fromCode(
                    'dag_invalid',
                    422,
                    sprintf('Workflow DAG depth exceeds maximum allowed depth of %d.', self::MAX_DEPTH),
                );
            }

            foreach ($adj[$current] as $next) {
                $depth[$next] = max($depth[$next] ?? 1, $currentDepth + 1);
                if ($depth[$next] > self::MAX_DEPTH) {
                    throw WorkflowsProblems::fromCode(
                        'dag_invalid',
                        422,
                        sprintf('Workflow DAG depth exceeds maximum allowed depth of %d.', self::MAX_DEPTH),
                    );
                }
                --$incoming[$next];
                if ($incoming[$next] === 0) {
                    $queue[] = $next;
                }
            }
        }

        if (count($order) !== $nodeCount) {
            throw WorkflowsProblems::fromCode('dag_invalid', 422, 'Workflow DAG contains a cycle.');
        }

        return [
            'node_count' => $nodeCount,
            'edge_count' => count($edges),
            'max_depth' => $maxDepth,
            'topological_order' => $order,
        ];
    }

    /**
     * Executes PG 19 `WITH RECURSIVE ... CYCLE` check against an edge JSON payload.
     *
     * @param list<array<string, mixed>> $edges
     */
    private function assertPgRecursiveCycleFree(array $edges): void
    {
        if ($this->db === null || $edges === []) {
            return;
        }

        $edgesJson = json_encode($edges, JSON_THROW_ON_ERROR);
        $sql = <<<'SQL'
            WITH RECURSIVE edge_list AS (
                SELECT (e->>'from')::text AS from_node, (e->>'to')::text AS to_node
                FROM jsonb_array_elements(?::jsonb) AS e
            ),
            walk AS (
                SELECT from_node AS node_id, to_node AS next_node, 1 AS depth
                FROM edge_list
                UNION ALL
                SELECT w.next_node, el.to_node, w.depth + 1
                FROM walk w
                JOIN edge_list el ON el.from_node = w.next_node
                WHERE w.depth <= ?
            ) CYCLE next_node SET is_cycle USING path_col
            SELECT bool_or(is_cycle) AS has_cycle, COALESCE(MAX(depth), 0) AS max_depth
            FROM walk
            SQL;

        $row = $this->db->selectOne($sql, [$edgesJson, self::MAX_DEPTH + 1], false);
        $data = $row !== null ? (array) $row : [];
        if ((bool) ($data['has_cycle'] ?? false)) {
            throw WorkflowsProblems::fromCode('dag_invalid', 422, 'Workflow DAG cycle detected by PostgreSQL WITH RECURSIVE CYCLE.');
        }
        if ((int) ($data['max_depth'] ?? 0) > self::MAX_DEPTH) {
            throw WorkflowsProblems::fromCode(
                'dag_invalid',
                422,
                sprintf('Workflow DAG depth exceeds maximum allowed depth of %d.', self::MAX_DEPTH),
            );
        }
    }
}
