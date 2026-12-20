<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibility;
use FlexCrm\Modules\Tasks\Application\SavedView\Services\SavedViewRowScope;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Illuminate\Database\ConnectionInterface;

/**
 * Owner projection query supplying Tasks deadlines and planned intervals to Calendar workspace window.
 *
 * Strictly enforces `tsk.task.view` (canonical `tasks.task.view`), SavedView row scoping, and per-field
 * FLS (`due_at`, `planned_start_at`, `estimated_seconds`, `title`, `status`, `project_id`).
 * Never emits free/busy availability; Calendar alone computes busy intervals.
 */
final readonly class ReadTaskCalendarWindowQuery
{
    /** @var list<string> */
    public const array FIELDS = [
        'id', 'title', 'status', 'project_id', 'assignee_id', 'author_id', 'department_id',
        'due_at', 'planned_start_at', 'estimated_seconds', 'version',
    ];

    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private SavedViewVisibility $visibility,
        private SavedViewRowScope $rowScope = new SavedViewRowScope(),
    ) {}

    /**
     * @param array{start: string, id: string, tieBreaker: string}|null $cursor
     * @return array{
     *     state: string,
     *     items: list<array<string, mixed>>,
     *     nextCursor: array{start: string, id: string, tieBreaker: string}|null
     * }
     */
    #[\NoDiscard]
    public function readWindow(
        DateTimeImmutable $startUtc,
        DateTimeImmutable $endUtc,
        string $tzid,
        ?string $projectId,
        int $limit,
        ?array $cursor,
        ?DateTimeImmutable $nowUtc = null,
    ): array {
        $grant = $this->access->prepare('tsk.task.view', self::FIELDS, feature: TaskAccess::FEATURE, collection: true);
        if ($grant->staleEntitlements) {
            return ['state' => 'ready', 'items' => [], 'nextCursor' => null];
        }

        $canDueAt = $grant->fields->mode('due_at')->covers(FieldPolicyMode::ReadOnly);
        $canPlannedStart = $grant->fields->mode('planned_start_at')->covers(FieldPolicyMode::ReadOnly);
        $canEstimatedSeconds = $grant->fields->mode('estimated_seconds')->covers(FieldPolicyMode::ReadOnly);

        $includePlanned = $canPlannedStart && ($canEstimatedSeconds || $canDueAt);
        if (!$canDueAt && !$includePlanned) {
            return ['state' => 'ready', 'items' => [], 'nextCursor' => null];
        }

        $visibility = $this->visibility->resolve($grant, SavedViewTarget::Task);
        $scopeGrant = $grant->permission === 'tasks.task.view'
            ? new PreparedAuthorization(
                connection: $grant->connection,
                accountId: $grant->accountId,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                principalType: $grant->principalType,
                principalId: $grant->principalId,
                activeRoleId: $grant->activeRoleId,
                activeRoleSlug: $grant->activeRoleSlug,
                sessionId: $grant->sessionId,
                assignmentId: $grant->assignmentId,
                sessionEpoch: $grant->sessionEpoch,
                roleRevision: $grant->roleRevision,
                policyEpoch: $grant->policyEpoch,
                accessEpoch: $grant->accessEpoch,
                orgScopeEpoch: $grant->orgScopeEpoch,
                hierarchyEpoch: $grant->hierarchyEpoch,
                permission: 'tsk.task.view',
                fields: $grant->fields,
                staleEntitlements: $grant->staleEntitlements,
                dataScope: $grant->dataScope,
                departmentPlan: $grant->departmentPlan,
                condition: $grant->condition,
                stageScope: $grant->stageScope,
                companyScopeIds: $grant->companyScopeIds,
                mutation: $grant->mutation,
            )
            : $grant;
        $tz = new DateTimeZone($tzid);
        $utc = new DateTimeZone('UTC');
        $now = ($nowUtc ?? new DateTimeImmutable('now', $utc))->setTimezone($utc);
        $startStr = $startUtc->setTimezone($utc)->format(DATE_ATOM);
        $endStr = $endUtc->setTimezone($utc)->format(DATE_ATOM);
        $fetchLimit = max(1, min(200, $limit)) + 1;

        $rows = $this->access->execute($grant, function (ConnectionInterface $db) use (
            $grant,
            $scopeGrant,
            $visibility,
            $canDueAt,
            $includePlanned,
            $canEstimatedSeconds,
            $projectId,
            $startStr,
            $endStr,
            $cursor,
            $fetchLimit,
        ): array {
            $table = TaskTable::Tasks->qualified($db);
            $hasEstimatedSecondsCol = $this->hasColumn($db, $table, 'estimated_seconds');
            $estExpr = $hasEstimatedSecondsCol
                ? 'COALESCE(NULLIF(r.estimated_seconds, 0), COALESCE(r.estimated_minutes, 0) * 60)'
                : '(COALESCE(r.estimated_minutes, 0) * 60)';

            $branches = [];
            $bindings = [];

            if ($canDueAt) {
                $scopeBindings = [];
                $predicate = $this->rowScope->predicate(SavedViewTarget::Task, $scopeGrant, $visibility, $scopeBindings);
                $projectSql = '';
                $branchBindings = [$grant->companyId, ...$scopeBindings, $startStr, $endStr];
                if ($projectId !== null) {
                    $projectSql = ' AND r.project_id = ?::uuid';
                    $branchBindings[] = $projectId;
                }

                $branches[] = <<<SQL
                    SELECT
                        r.id,
                        r.title,
                        r.status,
                        r.project_id,
                        r.version,
                        r.due_at,
                        NULL::timestamptz AS planned_start_at,
                        NULL::integer AS estimated_seconds,
                        r.due_at AS item_start,
                        r.due_at AS item_end,
                        'task_due'::text AS item_kind
                    FROM {$table} AS r
                    WHERE r.company_id = ?::uuid
                      AND r.deleted_at IS NULL
                      AND ({$predicate})
                      AND r.due_at IS NOT NULL
                      AND r.due_at >= ?::timestamptz
                      AND r.due_at < ?::timestamptz{$projectSql}
                    SQL;
                array_push($bindings, ...$branchBindings);
            }

            if ($includePlanned) {
                $scopeBindings = [];
                $predicate = $this->rowScope->predicate(SavedViewTarget::Task, $scopeGrant, $visibility, $scopeBindings);

                // Compute interval end strictly from FLS-permitted fields only.
                if ($canEstimatedSeconds && $canDueAt) {
                    $plannedEndExpr = "CASE WHEN {$estExpr} > 0 THEN r.planned_start_at + pg_catalog.make_interval(secs => {$estExpr}) ELSE r.due_at END";
                    $selectDue = 'r.due_at';
                    $selectEst = $estExpr.'::integer';
                } elseif ($canEstimatedSeconds) {
                    $plannedEndExpr = "CASE WHEN {$estExpr} > 0 THEN r.planned_start_at + pg_catalog.make_interval(secs => {$estExpr}) ELSE NULL::timestamptz END";
                    $selectDue = 'NULL::timestamptz';
                    $selectEst = $estExpr.'::integer';
                } else {
                    $plannedEndExpr = 'r.due_at';
                    $selectDue = 'r.due_at';
                    $selectEst = 'NULL::integer';
                }

                $projectSql = '';
                $branchBindings = [$grant->companyId, ...$scopeBindings, $endStr, $startStr];
                if ($projectId !== null) {
                    $projectSql = ' AND r.project_id = ?::uuid';
                    $branchBindings[] = $projectId;
                }

                $branches[] = <<<SQL
                    SELECT
                        r.id,
                        r.title,
                        r.status,
                        r.project_id,
                        r.version,
                        {$selectDue} AS due_at,
                        r.planned_start_at,
                        {$selectEst} AS estimated_seconds,
                        r.planned_start_at AS item_start,
                        {$plannedEndExpr} AS item_end,
                        'task_planned'::text AS item_kind
                    FROM {$table} AS r
                    WHERE r.company_id = ?::uuid
                      AND r.deleted_at IS NULL
                      AND ({$predicate})
                      AND r.planned_start_at IS NOT NULL
                      AND r.planned_start_at < ?::timestamptz
                      AND ({$plannedEndExpr}) IS NOT NULL
                      AND ({$plannedEndExpr}) > r.planned_start_at
                      AND ({$plannedEndExpr}) > ?::timestamptz{$projectSql}
                    SQL;
                array_push($bindings, ...$branchBindings);
            }

            $unionSql = implode("\nUNION ALL\n", $branches);
            $cursorSql = '';
            if ($cursor !== null) {
                $cursorSql = 'WHERE (w.item_start, w.id, w.item_kind) > (?::timestamptz, ?::uuid, ?::text)';
                $bindings[] = $cursor['start'];
                $bindings[] = $cursor['id'];
                $bindings[] = $cursor['tieBreaker'];
            }
            $bindings[] = $fetchLimit;

            return $db->select(
                "SELECT * FROM (\n{$unionSql}\n) AS w\n{$cursorSql}\nORDER BY w.item_start ASC, w.id ASC, w.item_kind ASC\nLIMIT ?",
                $bindings,
                false,
            );
        });

        $hasMore = count($rows) >= $fetchLimit;
        if ($hasMore) {
            array_pop($rows);
        }

        $items = [];
        $nextCursor = null;

        foreach ($rows as $row) {
            $itemStartUtc = (new DateTimeImmutable((string) $row->item_start))->setTimezone($utc);
            $itemEndUtc = (new DateTimeImmutable((string) $row->item_end))->setTimezone($utc);
            $itemKind = (string) $row->item_kind;
            $id = (string) $row->id;

            $projected = $this->fields->projectRead($grant->fields, [
                'id' => $id,
                'title' => (string) $row->title,
                'status' => (string) $row->status,
                'project_id' => $row->project_id !== null ? (string) $row->project_id : null,
                'due_at' => $row->due_at !== null ? (new DateTimeImmutable((string) $row->due_at))->setTimezone($tz)->format(DATE_ATOM) : null,
                'planned_start_at' => $row->planned_start_at !== null ? (new DateTimeImmutable((string) $row->planned_start_at))->setTimezone($tz)->format(DATE_ATOM) : null,
                'estimated_seconds' => $row->estimated_seconds !== null ? (int) $row->estimated_seconds : null,
                'version' => (int) $row->version,
            ]);

            $status = isset($projected['status']) && is_string($projected['status']) ? $projected['status'] : null;
            $isOverdue = false;
            if ($canDueAt && $row->due_at !== null) {
                $dueUtc = (new DateTimeImmutable((string) $row->due_at))->setTimezone($utc);
                $isOverdue = $dueUtc < $now && !in_array($status, ['done', 'cancelled'], true);
            }

            $item = [
                'source' => 'tasks',
                'owner' => 'tasks',
                'kind' => $itemKind,
                'id' => $id,
                'entityId' => $id,
                'instanceKey' => $itemKind.':'.$id,
                'start' => $itemStartUtc->setTimezone($tz)->format(DATE_ATOM),
                'end' => $itemEndUtc->setTimezone($tz)->format(DATE_ATOM),
                'tzid' => $tzid,
                'isPoint' => $itemKind === 'task_due',
                'overdue' => $isOverdue,
                'version' => (int) $row->version,
                'allowedActions' => ['open_owner'],
            ];

            if (array_key_exists('title', $projected)) {
                $item['title'] = $projected['title'];
            }
            if (array_key_exists('status', $projected)) {
                $item['status'] = $projected['status'];
            }
            if (array_key_exists('project_id', $projected)) {
                $item['projectId'] = $projected['project_id'];
            }
            if ($itemKind === 'task_planned' && array_key_exists('estimated_seconds', $projected) && $projected['estimated_seconds'] !== null) {
                $item['estimatedSeconds'] = $projected['estimated_seconds'];
            }

            $items[] = $item;
            $nextCursor = [
                'start' => $itemStartUtc->format('Y-m-d\TH:i:s.uP'),
                'id' => $id,
                'tieBreaker' => $itemKind,
            ];
        }

        return [
            'state' => 'ready',
            'items' => $items,
            'nextCursor' => $hasMore ? $nextCursor : null,
        ];
    }

    private function hasColumn(ConnectionInterface $db, string $qualifiedTable, string $column): bool
    {
        [$schema, $table] = explode('.', $qualifiedTable, 2);

        return (bool) $db->scalar(
            'SELECT 1 FROM pg_catalog.pg_attribute a
             JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
             JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND a.attname = ? AND NOT a.attisdropped AND a.attnum > 0
             LIMIT 1',
            [$schema, $table, $column],
            false,
        );
    }
}
