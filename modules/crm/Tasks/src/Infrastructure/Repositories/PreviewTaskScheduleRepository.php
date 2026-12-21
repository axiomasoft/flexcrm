<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyCycle;
use Illuminate\Database\ConnectionInterface;

final readonly class PreviewTaskScheduleRepository
{
    private const int WORKDAY_START_HOUR = 9;
    private const int WORKDAY_END_HOUR = 18;
    private const int MAX_GRAPH_NODES = 200;
    private const int MAX_WINDOW_LIMIT = 50;

    public function __construct(
        private ScopedDatabasePort $db,
        private string $signingSecret = 'flexcrm-tasks-schedule-plan-v1',
    ) {}

    /**
     * @param callable(array<string, mixed>): bool $canRead
     * @return array{items: list<array<string, mixed>>, dependencies: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function readWindow(
        string $companyId,
        ?string $projectId,
        string $fromIso,
        string $untilIso,
        ?string $q,
        ?string $status,
        ?string $cursor,
        int $limit,
        callable $canRead,
    ): array {
        $from = self::parseTimestamp($fromIso);
        $until = self::parseTimestamp($untilIso);
        if ($until < $from) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'Window until must be >= from.');
        }
        $limit = max(1, min(self::MAX_WINDOW_LIMIT, $limit));
        $db = $this->db->connection();

        $query = $db->table('tasks.tsk_tasks')
            ->where('company_id', $companyId)
            ->whereNull('deleted_at');

        if ($projectId !== null && $projectId !== '') {
            $query->where('project_id', strtolower($projectId));
        }
        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }
        if ($q !== null && trim($q) !== '') {
            $query->where('title', 'ILIKE', '%'.trim($q).'%');
        }

        $query->where(function ($sub) use ($from, $until): void {
            $fromStr = $from->format('Y-m-d H:i:s.uP');
            $untilStr = $until->format('Y-m-d H:i:s.uP');
            $sub->whereBetween('planned_start_at', [$fromStr, $untilStr])
                ->orWhereBetween('due_at', [$fromStr, $untilStr])
                ->orWhere(function ($inner) use ($fromStr, $untilStr): void {
                    $inner->whereNull('planned_start_at')
                        ->whereNull('due_at')
                        ->whereBetween('created_at', [$fromStr, $untilStr]);
                });
        });

        $query->orderByRaw('COALESCE(planned_start_at, due_at, created_at) ASC, id ASC');

        $rows = $query->get([
            'id', 'company_id', 'project_id', 'author_id', 'assignee_id', 'department_id',
            'title', 'status', 'planned_start_at', 'estimated_seconds', 'due_at',
            'version', 'recurrence_rule_id', 'occurrence_key', 'recurrence_detached', 'created_at',
        ]);

        $cursorPassed = $cursor === null || $cursor === '';
        $items = [];
        $visibleIds = [];
        $hasMore = false;

        foreach ($rows as $row) {
            $task = self::normalizeTaskRow((array) $row);
            if (!$cursorPassed) {
                if ($task['id'] === $cursor) {
                    $cursorPassed = true;
                }
                continue;
            }
            if (!$canRead($task)) {
                continue;
            }
            if (count($items) >= $limit) {
                $hasMore = true;
                break;
            }
            $items[] = $task;
            $visibleIds[$task['id']] = true;
        }

        $dependencies = [];
        $hiddenPredecessors = [];
        if ($visibleIds !== []) {
            $idList = array_keys($visibleIds);
            $depRows = $db->table('tasks.tsk_dependencies')
                ->where('company_id', $companyId)
                ->where(function ($sub) use ($idList): void {
                    $sub->whereIn('predecessor_task_id', $idList)
                        ->orWhereIn('successor_task_id', $idList);
                })
                ->orderBy('id')
                ->get(['id', 'project_id', 'predecessor_task_id', 'successor_task_id', 'dependency_type', 'lag_minutes']);

            foreach ($depRows as $dep) {
                $pred = (string) $dep->predecessor_task_id;
                $succ = (string) $dep->successor_task_id;
                if (isset($visibleIds[$pred]) && isset($visibleIds[$succ])) {
                    $dependencies[] = [
                        'id' => (string) $dep->id,
                        'project_id' => (string) $dep->project_id,
                        'predecessor_task_id' => $pred,
                        'successor_task_id' => $succ,
                        'dependency_type' => (string) $dep->dependency_type,
                        'lag_minutes' => (int) $dep->lag_minutes,
                    ];
                } elseif (isset($visibleIds[$succ]) && !isset($visibleIds[$pred])) {
                    $hiddenPredecessors[$succ] = true;
                }
            }
        }

        foreach ($items as &$item) {
            $item['has_hidden_predecessor'] = isset($hiddenPredecessors[$item['id']]);
        }
        unset($item);

        $nextCursor = $hasMore && $items !== [] ? $items[count($items) - 1]['id'] : null;

        return [
            'items' => $items,
            'dependencies' => $dependencies,
            'next_cursor' => $nextCursor,
        ];
    }

    /**
     * @param callable(array<string, mixed>): bool $canRead
     * @return array{impacts: list<array<string, mixed>>, planToken: string, versions: array<string, int>, zone: string}
     */
    public function preview(
        string $companyId,
        string $taskId,
        string $plannedStartAtIso,
        int $estimatedSeconds,
        string $zoneName,
        callable $canRead,
    ): array {
        $zone = self::parseZone($zoneName);
        $proposedStart = self::parseTimestamp($plannedStartAtIso);
        if ($estimatedSeconds < 0) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'estimatedSeconds must be >= 0.');
        }

        $db = $this->db->connection();
        $rootRow = $db->table('tasks.tsk_tasks')
            ->where('company_id', $companyId)
            ->where('id', strtolower($taskId))
            ->whereNull('deleted_at')
            ->first([
                'id', 'company_id', 'project_id', 'author_id', 'assignee_id', 'department_id',
                'title', 'status', 'planned_start_at', 'estimated_seconds', 'due_at', 'version',
            ]);

        if ($rootRow === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'tasks.task_not_found', 'Task not found.');
        }

        $rootTask = self::normalizeTaskRow((array) $rootRow);
        if (!$canRead($rootTask)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'tasks.authorization_denied', 'Task is not accessible.');
        }

        $projectId = $rootTask['project_id'];
        [$tasks, $edges] = $this->loadProjectGraph($db, $companyId, $projectId, lock: false, fallbackTask: $rootTask);

        $result = $this->computeSchedule($tasks, $edges, $rootTask['id'], $proposedStart, $estimatedSeconds, $zone, $canRead);
        $token = $this->signPlanToken([
            'company_id' => $companyId,
            'project_id' => $projectId,
            'task_id' => $rootTask['id'],
            'planned_start_at' => $proposedStart->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'estimated_seconds' => $estimatedSeconds,
            'zone' => $zone->getName(),
            'graph_hash' => $result['graph_hash'],
            'calendar_hash' => $result['calendar_hash'],
            'versions' => $result['versions'],
        ]);

        return [
            'impacts' => $result['impacts'],
            'planToken' => $token,
            'versions' => $result['versions'],
            'zone' => $zone->getName(),
        ];
    }

    /**
     * @param array<string, int> $expectedVersions
     * @param callable(array<string, mixed>): bool $canWrite
     * @return array{updated: list<array<string, mixed>>, idempotent_replay: bool}
     */
    public function apply(
        string $companyId,
        string $taskId,
        string $planToken,
        array $expectedVersions,
        ?string $idempotencyKey,
        callable $canWrite,
    ): array {
        $payload = $this->verifyPlanToken($planToken);
        if ($payload['company_id'] !== $companyId || $payload['task_id'] !== strtolower($taskId)) {
            throw new DomainProblem(ProblemCategory::Conflict, 'tasks.schedule_token_mismatch', 'Plan token does not match task or company scope.');
        }

        if ($expectedVersions !== []) {
            foreach ($payload['versions'] as $tid => $ver) {
                if (!isset($expectedVersions[$tid]) || (int) $expectedVersions[$tid] !== (int) $ver) {
                    throw new DomainProblem(ProblemCategory::Conflict, 'tasks.stale_version', 'Expected versions do not match the previewed plan.');
                }
            }
        }

        $zone = self::parseZone($payload['zone']);
        $proposedStart = self::parseTimestamp($payload['planned_start_at']);
        $estimatedSeconds = (int) $payload['estimated_seconds'];
        $projectId = $payload['project_id'];

        $db = $this->db->connection();

        return $db->transaction(function () use (
            $db, $companyId, $projectId, $taskId, $proposedStart, $estimatedSeconds, $zone, $payload, $idempotencyKey, $canWrite,
        ): array {
            // Acquire the same transactional fence used by CreateTaskDependencyAction / DeleteTaskDependencyAction.
            $db->statement("SELECT pg_catalog.pg_advisory_xact_lock(crm.advisory_key('tsk_dep', ?::text))", [$companyId]);

            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $existing = $this->findIdempotentResult($db, $companyId, $idempotencyKey);
                if ($existing !== null) {
                    return ['updated' => $existing, 'idempotent_replay' => true];
                }
            }

            $rootRow = $db->table('tasks.tsk_tasks')
                ->where('company_id', $companyId)
                ->where('id', strtolower($taskId))
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first([
                    'id', 'company_id', 'project_id', 'author_id', 'assignee_id', 'department_id',
                    'title', 'status', 'planned_start_at', 'estimated_seconds', 'due_at', 'version',
                ]);

            if ($rootRow === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'tasks.task_not_found', 'Task not found.');
            }
            $rootTask = self::normalizeTaskRow((array) $rootRow);

            [$tasks, $edges] = $this->loadProjectGraph($db, $companyId, $projectId, lock: true, fallbackTask: $rootTask);
            $result = $this->computeSchedule($tasks, $edges, $rootTask['id'], $proposedStart, $estimatedSeconds, $zone, $canWrite);

            if ($result['graph_hash'] !== $payload['graph_hash']) {
                throw new DomainProblem(ProblemCategory::Conflict, 'tasks.schedule_graph_changed', 'Dependency graph changed since preview.');
            }
            if ($result['calendar_hash'] !== $payload['calendar_hash']) {
                throw new DomainProblem(ProblemCategory::Conflict, 'tasks.schedule_calendar_changed', 'Working calendar changed since preview.');
            }
            if ($result['versions'] !== $payload['versions']) {
                throw new DomainProblem(ProblemCategory::Conflict, 'tasks.stale_version', 'One or more affected tasks changed since preview.');
            }

            $updated = [];
            foreach ($result['impacts'] as $impact) {
                $tid = $impact['task_id'];
                $expectedVer = $impact['version'];
                $affected = $db->table('tasks.tsk_tasks')
                    ->where('company_id', $companyId)
                    ->where('id', $tid)
                    ->where('version', $expectedVer)
                    ->whereNull('deleted_at')
                    ->update([
                        'planned_start_at' => $impact['planned_start_at'],
                        'estimated_seconds' => $impact['estimated_seconds'],
                        'version' => $expectedVer + 1,
                    ]);

                if ($affected !== 1) {
                    throw new DomainProblem(ProblemCategory::Conflict, 'tasks.stale_version', 'Concurrent task update detected during schedule apply.');
                }

                $updated[] = [
                    'task_id' => $tid,
                    'planned_start_at' => $impact['planned_start_at'],
                    'planned_end_at' => $impact['planned_end_at'],
                    'estimated_seconds' => $impact['estimated_seconds'],
                    'due_at' => $impact['due_at'],
                    'version' => $expectedVer + 1,
                ];
            }

            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $this->storeIdempotentResult($db, $companyId, $idempotencyKey, $updated);
            }

            return ['updated' => $updated, 'idempotent_replay' => false];
        });
    }

    /**
     * @param array<string, mixed> $fallbackTask
     * @return array{0: array<string, array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function loadProjectGraph(
        ConnectionInterface $db,
        string $companyId,
        ?string $projectId,
        bool $lock,
        array $fallbackTask,
    ): array {
        if ($projectId === null) {
            return [[$fallbackTask['id'] => $fallbackTask], []];
        }

        $taskQuery = $db->table('tasks.tsk_tasks')
            ->where('company_id', $companyId)
            ->where('project_id', $projectId)
            ->whereNull('deleted_at')
            ->orderBy('id');
        if ($lock) {
            $taskQuery->lockForUpdate();
        }
        $taskRows = $taskQuery->limit(self::MAX_GRAPH_NODES + 1)->get([
            'id', 'company_id', 'project_id', 'author_id', 'assignee_id', 'department_id',
            'title', 'status', 'planned_start_at', 'estimated_seconds', 'due_at', 'version',
        ]);
        if (count($taskRows) > self::MAX_GRAPH_NODES) {
            throw new DomainProblem(ProblemCategory::Validation, 'tasks.schedule_graph_too_large', 'Project dependency graph exceeds maximum schedule preview size.');
        }

        $tasks = [];
        foreach ($taskRows as $row) {
            $t = self::normalizeTaskRow((array) $row);
            $tasks[$t['id']] = $t;
        }

        $edgeRows = $db->table('tasks.tsk_dependencies')
            ->where('company_id', $companyId)
            ->where('project_id', $projectId)
            ->orderBy('predecessor_task_id')
            ->orderBy('successor_task_id')
            ->get(['predecessor_task_id', 'successor_task_id', 'dependency_type', 'lag_minutes']);

        $edges = [];
        foreach ($edgeRows as $e) {
            $edges[] = [
                'predecessor_task_id' => (string) $e->predecessor_task_id,
                'successor_task_id' => (string) $e->successor_task_id,
                'dependency_type' => (string) $e->dependency_type,
                'lag_minutes' => (int) $e->lag_minutes,
            ];
        }

        return [$tasks, $edges];
    }

    /**
     * @param array<string, array<string, mixed>> $tasks
     * @param list<array<string, mixed>> $edges
     * @param callable(array<string, mixed>): bool $canAccess
     * @return array{impacts: list<array<string, mixed>>, versions: array<string, int>, graph_hash: string, calendar_hash: string}
     */
    private function computeSchedule(
        array $tasks,
        array $edges,
        string $rootId,
        DateTimeImmutable $proposedStart,
        int $estimatedSeconds,
        DateTimeZone $zone,
        callable $canAccess,
    ): array {
        // Detect any cycle in the graph.
        $adj = [];
        $inEdges = [];
        foreach ($edges as $edge) {
            $p = $edge['predecessor_task_id'];
            $s = $edge['successor_task_id'];
            if ($p === $s) {
                throw new DomainProblem(ProblemCategory::Validation, 'tasks.dependency_cycle_detected', 'The dependency graph contains a cycle.');
            }
            $adj[$p][] = $edge;
            $inEdges[$s][] = $edge;
        }
        $this->assertAcyclic($adj);

        // Find all downstream tasks reachable from rootId.
        $reachable = [$rootId => true];
        $queue = [$rootId];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($adj[$cur] ?? [] as $edge) {
                $next = $edge['successor_task_id'];
                if (!isset($reachable[$next])) {
                    $reachable[$next] = true;
                    $queue[] = $next;
                }
            }
        }

        // Verify access to every reachable task AND every predecessor of reachable tasks (hidden vertex blocks calculation).
        foreach (array_keys($reachable) as $tid) {
            if (!isset($tasks[$tid]) || !$canAccess($tasks[$tid])) {
                throw new DomainProblem(ProblemCategory::Authorization, 'tasks.schedule_hidden_dependency', 'Cannot compute schedule across inaccessible tasks.');
            }
            foreach ($inEdges[$tid] ?? [] as $edge) {
                $predId = $edge['predecessor_task_id'];
                if (!isset($tasks[$predId]) || !$canAccess($tasks[$predId])) {
                    throw new DomainProblem(ProblemCategory::Authorization, 'tasks.schedule_hidden_dependency', 'Cannot compute schedule across inaccessible predecessor.');
                }
            }
        }

        // Topological sort of reachable subgraph.
        $order = $this->topologicalSort(array_keys($reachable), $edges);

        $computedStart = [];
        $computedEnd = [];
        $computedEst = [];

        $rootSnappedStart = self::snapToWorkingTime($proposedStart, $zone);
        $computedStart[$rootId] = $rootSnappedStart;
        $computedEst[$rootId] = $estimatedSeconds;
        $computedEnd[$rootId] = self::addWorkingSeconds($rootSnappedStart, $estimatedSeconds, $zone);

        foreach ($order as $tid) {
            if ($tid === $rootId) {
                continue;
            }
            $task = $tasks[$tid];
            $est = max(0, (int) ($task['estimated_seconds'] ?? 3600));
            $currentStart = $task['planned_start_at'] !== null
                ? self::parseTimestamp($task['planned_start_at'])
                : $rootSnappedStart;
            $bestStart = self::snapToWorkingTime($currentStart, $zone);

            foreach ($inEdges[$tid] ?? [] as $edge) {
                $predId = $edge['predecessor_task_id'];
                if (!isset($computedStart[$predId])) {
                    continue;
                }
                $lagSeconds = ((int) $edge['lag_minutes']) * 60;
                $type = $edge['dependency_type'];
                $predStart = $computedStart[$predId];
                $predEnd = $computedEnd[$predId];

                $constraintStart = match ($type) {
                    'SS', 'start_to_start' => self::addWorkingSeconds($predStart, $lagSeconds, $zone),
                    'FF', 'finish_to_finish' => self::subtractWorkingSeconds(self::addWorkingSeconds($predEnd, $lagSeconds, $zone), $est, $zone),
                    'SF', 'start_to_finish' => self::subtractWorkingSeconds(self::addWorkingSeconds($predStart, $lagSeconds, $zone), $est, $zone),
                    default => self::addWorkingSeconds($predEnd, $lagSeconds, $zone), // FS / finish_to_start
                };

                if ($constraintStart > $bestStart) {
                    $bestStart = $constraintStart;
                }
            }

            $computedStart[$tid] = $bestStart;
            $computedEst[$tid] = $est;
            $computedEnd[$tid] = self::addWorkingSeconds($bestStart, $est, $zone);
        }

        $impacts = [];
        $versions = [];
        foreach ($order as $tid) {
            $task = $tasks[$tid];
            $newStartUtc = $computedStart[$tid]->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            $newEndUtc = $computedEnd[$tid]->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            $impacts[] = [
                'task_id' => $tid,
                'previous_planned_start_at' => $task['planned_start_at'],
                'planned_start_at' => $newStartUtc,
                'planned_end_at' => $newEndUtc,
                'previous_estimated_seconds' => $task['estimated_seconds'],
                'estimated_seconds' => $computedEst[$tid],
                'due_at' => $task['due_at'],
                'version' => (int) $task['version'],
            ];
            $versions[$tid] = (int) $task['version'];
        }
        ksort($versions);

        $graphHash = hash('sha256', json_encode($edges, JSON_THROW_ON_ERROR));
        $calendarHash = hash('sha256', $zone->getName().'|mon-fri|'.self::WORKDAY_START_HOUR.'-'.self::WORKDAY_END_HOUR);

        return [
            'impacts' => $impacts,
            'versions' => $versions,
            'graph_hash' => $graphHash,
            'calendar_hash' => $calendarHash,
        ];
    }

    /**
     * @param array<string, list<array<string, mixed>>> $adj
     */
    private function assertAcyclic(array $adj): void
    {
        $state = []; // 0=unvisited, 1=visiting, 2=visited
        $dfs = function (string $node) use (&$dfs, &$state, $adj): void {
            $state[$node] = 1;
            foreach ($adj[$node] ?? [] as $edge) {
                $next = $edge['successor_task_id'];
                if (($state[$next] ?? 0) === 1) {
                    throw new DomainProblem(ProblemCategory::Validation, 'tasks.dependency_cycle_detected', 'The dependency graph contains a cycle.');
                }
                if (($state[$next] ?? 0) === 0) {
                    $dfs($next);
                }
            }
            $state[$node] = 2;
        };

        foreach (array_keys($adj) as $node) {
            if (($state[$node] ?? 0) === 0) {
                $dfs($node);
            }
        }
    }

    /**
     * @param list<string> $nodes
     * @param list<array<string, mixed>> $edges
     * @return list<string>
     */
    private function topologicalSort(array $nodes, array $edges): array
    {
        $nodeSet = array_fill_keys($nodes, true);
        $inDegree = array_fill_keys($nodes, 0);
        $adj = [];

        foreach ($edges as $edge) {
            $p = $edge['predecessor_task_id'];
            $s = $edge['successor_task_id'];
            if (isset($nodeSet[$p]) && isset($nodeSet[$s])) {
                $adj[$p][] = $s;
                $inDegree[$s]++;
            }
        }

        $queue = [];
        foreach ($inDegree as $n => $deg) {
            if ($deg === 0) {
                $queue[] = $n;
            }
        }
        sort($queue);

        $order = [];
        while ($queue !== []) {
            $cur = array_shift($queue);
            $order[] = $cur;
            foreach ($adj[$cur] ?? [] as $next) {
                $inDegree[$next]--;
                if ($inDegree[$next] === 0) {
                    $queue[] = $next;
                    sort($queue);
                }
            }
        }

        if (count($order) !== count($nodes)) {
            throw new DomainProblem(ProblemCategory::Validation, 'tasks.dependency_cycle_detected', 'The dependency graph contains a cycle.');
        }

        return $order;
    }

    public static function snapToWorkingTime(DateTimeImmutable $dt, DateTimeZone $zone): DateTimeImmutable
    {
        $local = $dt->setTimezone($zone);
        $dow = (int) $local->format('N'); // 1=Mon .. 7=Sun
        $hour = (int) $local->format('G');
        $min = (int) $local->format('i');
        $sec = (int) $local->format('s');

        if ($dow >= 6) {
            $daysToMonday = 8 - $dow;
            return $local->modify("+{$daysToMonday} days")->setTime(self::WORKDAY_START_HOUR, 0, 0);
        }

        if ($hour < self::WORKDAY_START_HOUR) {
            return $local->setTime(self::WORKDAY_START_HOUR, 0, 0);
        }

        if ($hour > self::WORKDAY_END_HOUR || ($hour === self::WORKDAY_END_HOUR && ($min > 0 || $sec > 0))) {
            $next = $local->modify('+1 day')->setTime(self::WORKDAY_START_HOUR, 0, 0);
            return self::snapToWorkingTime($next, $zone);
        }

        return $local;
    }

    public static function addWorkingSeconds(DateTimeImmutable $start, int $seconds, DateTimeZone $zone): DateTimeImmutable
    {
        if ($seconds < 0) {
            return self::subtractWorkingSeconds($start, -$seconds, $zone);
        }
        $cur = self::snapToWorkingTime($start, $zone);
        $remaining = $seconds;

        while ($remaining > 0) {
            $dayEnd = $cur->setTime(self::WORKDAY_END_HOUR, 0, 0);
            $available = $dayEnd->getTimestamp() - $cur->getTimestamp();
            if ($remaining <= $available) {
                return $cur->modify("+{$remaining} seconds");
            }
            $remaining -= $available;
            $cur = self::snapToWorkingTime($cur->modify('+1 day')->setTime(self::WORKDAY_START_HOUR, 0, 0), $zone);
        }

        return $cur;
    }

    public static function subtractWorkingSeconds(DateTimeImmutable $end, int $seconds, DateTimeZone $zone): DateTimeImmutable
    {
        if ($seconds <= 0) {
            return self::snapToWorkingTime($end, $zone);
        }
        $cur = $end->setTimezone($zone);
        $remaining = $seconds;

        while ($remaining > 0) {
            $dow = (int) $cur->format('N');
            if ($dow >= 6) {
                $daysBack = $dow - 5;
                $cur = $cur->modify("-{$daysBack} days")->setTime(self::WORKDAY_END_HOUR, 0, 0);
                continue;
            }
            $dayStart = $cur->setTime(self::WORKDAY_START_HOUR, 0, 0);
            $available = $cur->getTimestamp() - $dayStart->getTimestamp();
            if ($available <= 0) {
                $cur = $cur->modify('-1 day')->setTime(self::WORKDAY_END_HOUR, 0, 0);
                continue;
            }
            if ($remaining <= $available) {
                return $cur->modify("-{$remaining} seconds");
            }
            $remaining -= $available;
            $cur = $cur->modify('-1 day')->setTime(self::WORKDAY_END_HOUR, 0, 0);
        }

        return $cur;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function signPlanToken(array $payload): string
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $b64 = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $b64, $this->signingSecret);

        return 'pt1.'.$b64.'.'.$sig;
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyPlanToken(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== 'pt1') {
            throw new DomainProblem(ProblemCategory::Validation, 'tasks.schedule_invalid_token', 'Invalid schedule planToken.');
        }
        $expectedSig = hash_hmac('sha256', $parts[1], $this->signingSecret);
        if (!hash_equals($expectedSig, $parts[2])) {
            throw new DomainProblem(ProblemCategory::Validation, 'tasks.schedule_invalid_token', 'Invalid schedule planToken signature.');
        }
        $decoded = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if ($decoded === false) {
            throw new DomainProblem(ProblemCategory::Validation, 'tasks.schedule_invalid_token', 'Malformed schedule planToken.');
        }
        $data = json_decode($decoded, true);
        if (!is_array($data) || !isset($data['company_id'], $data['task_id'], $data['graph_hash'], $data['calendar_hash'], $data['versions'])) {
            throw new DomainProblem(ProblemCategory::Validation, 'tasks.schedule_invalid_token', 'Incomplete schedule planToken.');
        }

        return $data;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function findIdempotentResult(ConnectionInterface $db, string $companyId, string $key): ?array
    {
        $row = $db->selectOne(
            'SELECT payload_json FROM tasks.sys_wakeups WHERE company_id = ? AND wakeup_type = ? AND dedupe_key = ? LIMIT 1',
            [$companyId, 'tsk.recurrence_materialize', 'schedule:'.$key],
            useReadPdo: false,
        );
        if ($row === null || !is_string($row->payload_json ?? null)) {
            return null;
        }
        $decoded = json_decode($row->payload_json, true);

        return is_array($decoded['updated'] ?? null) ? $decoded['updated'] : null;
    }

    /**
     * @param list<array<string, mixed>> $updated
     */
    private function storeIdempotentResult(ConnectionInterface $db, string $companyId, string $key, array $updated): void
    {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s.uP');
        $entityId = $updated[0]['task_id'] ?? '00000000-0000-7000-8000-000000000000';
        $db->insert(<<<'SQL'
            INSERT INTO tasks.sys_wakeups (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at, status, payload_json)
            VALUES (?, ?, ?, 'tasks.task', ?::uuid, ?, ?, 'done', ?::jsonb)
            SQL, [
                $companyId, 'tsk.recurrence_materialize', 'schedule:'.$key, $entityId,
                $now, $now, json_encode(['updated' => $updated], JSON_THROW_ON_ERROR),
            ]);
    }

    private static function parseZone(string $zoneName): DateTimeZone
    {
        try {
            return new DateTimeZone($zoneName);
        } catch (\Throwable) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'Invalid timezone.');
        }
    }

    private static function parseTimestamp(string $iso): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($iso);
        } catch (\Throwable) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'Invalid ISO-8601 timestamp.');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeTaskRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'company_id' => (string) $row['company_id'],
            'project_id' => isset($row['project_id']) ? (string) $row['project_id'] : null,
            'author_id' => isset($row['author_id']) ? (string) $row['author_id'] : null,
            'assignee_id' => isset($row['assignee_id']) ? (string) $row['assignee_id'] : null,
            'department_id' => isset($row['department_id']) ? (string) $row['department_id'] : null,
            'title' => (string) ($row['title'] ?? ''),
            'status' => (string) ($row['status'] ?? 'open'),
            'planned_start_at' => isset($row['planned_start_at']) && $row['planned_start_at'] !== null
                ? (new DateTimeImmutable((string) $row['planned_start_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')
                : null,
            'estimated_seconds' => isset($row['estimated_seconds']) && $row['estimated_seconds'] !== null
                ? (int) $row['estimated_seconds']
                : null,
            'due_at' => isset($row['due_at']) && $row['due_at'] !== null
                ? (new DateTimeImmutable((string) $row['due_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')
                : null,
            'version' => (int) ($row['version'] ?? 1),
            'recurrence_rule_id' => isset($row['recurrence_rule_id']) ? (string) $row['recurrence_rule_id'] : null,
            'occurrence_key' => isset($row['occurrence_key']) ? (string) $row['occurrence_key'] : null,
            'recurrence_detached' => (bool) ($row['recurrence_detached'] ?? false),
        ];
    }
}
