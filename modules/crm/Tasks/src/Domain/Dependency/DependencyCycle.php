<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Dependency;

use FlexCrm\Modules\Tasks\Domain\Entities\TaskDependency;

/**
 * Node-once reachability for a proposed predecessor → successor edge.
 *
 * A back-edge to a node still on the DFS path is a cycle, matching
 * `WITH RECURSIVE ... CYCLE` (`OR is_cycle`) without enumerating every path.
 */
final readonly class DependencyCycle
{
    /**
     * @param iterable<TaskDependency|object|array<int|string, mixed>> $edges
     */
    public static function wouldClose(string $predecessor, string $successor, iterable $edges): bool
    {
        $predecessor = strtolower(trim($predecessor));
        $successor = strtolower(trim($successor));
        if ($predecessor === '' || $successor === '' || $predecessor === $successor) {
            return true;
        }

        /** @var array<string, list<string>> $successors */
        $successors = [];
        foreach ($edges as $edge) {
            [$from, $to] = self::endpoints($edge);
            if ($from === '' || $to === '') {
                continue;
            }
            $successors[$from][] = $to;
        }

        return self::reaches($successors, $successor, $predecessor);
    }

    /**
     * @param array<string, list<string>> $successors
     */
    private static function reaches(array $successors, string $start, string $target): bool
    {
        /** @var array<string, int> $color 1 = on the current path, 2 = finished */
        $color = [];
        /** @var array<string, int> $progress */
        $progress = [];
        $stack = [$start];

        while ($stack !== []) {
            $node = $stack[array_key_last($stack)];
            if (($color[$node] ?? 0) === 0) {
                $color[$node] = 1;
            }
            $outgoing = $successors[$node] ?? [];
            $index = $progress[$node] ?? 0;
            if ($index >= count($outgoing)) {
                $color[$node] = 2;
                array_pop($stack);

                continue;
            }
            $progress[$node] = $index + 1;
            $next = $outgoing[$index];
            if ($next === $target || ($color[$next] ?? 0) === 1) {
                return true;
            }
            if (($color[$next] ?? 0) === 0) {
                $stack[] = $next;
            }
        }

        return false;
    }

    /** @return array{string, string} */
    private static function endpoints(mixed $edge): array
    {
        if ($edge instanceof TaskDependency) {
            return [strtolower($edge->predecessorTaskId), strtolower($edge->successorTaskId)];
        }
        if (is_object($edge)) {
            $from = $edge->predecessor_task_id ?? $edge->predecessorTaskId ?? null;
            $to = $edge->successor_task_id ?? $edge->successorTaskId ?? null;

            return [is_string($from) ? strtolower($from) : '', is_string($to) ? strtolower($to) : ''];
        }
        if (is_array($edge)) {
            $from = $edge['predecessor_task_id'] ?? $edge['predecessorTaskId'] ?? $edge[0] ?? null;
            $to = $edge['successor_task_id'] ?? $edge['successorTaskId'] ?? $edge[1] ?? null;

            return [is_string($from) ? strtolower($from) : '', is_string($to) ? strtolower($to) : ''];
        }

        return ['', ''];
    }
}
