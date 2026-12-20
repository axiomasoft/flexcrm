<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibility;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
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

    /** @var list<string> */
    private const array ALLOWED_CONDITIONS = [
        'dept_membership_filter',
        'tree_from_all_memberships',
        'include_member_of_group',
        'task_assignee_only',
    ];

    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private SavedViewVisibility $visibility,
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

        if ($scopeGrant->mutation
            || $scopeGrant->stageScope !== []
            || array_diff(array_keys($scopeGrant->condition), self::ALLOWED_CONDITIONS) !== []
            || $scopeGrant->permission !== 'tsk.task.view') {
            return ['state' => 'ready', 'items' => [], 'nextCursor' => null];
        }

        $scopeMode = match ($scopeGrant->dataScope) {
            'company', 'holding_all', 'holding_subtree' => 'all',
            'own' => 'own',
            'coassignee' => 'coassignee',
            'department', 'department_tree' => 'department',
            default => 'none',
        };
        if ($scopeMode === 'none') {
            return ['state' => 'ready', 'items' => [], 'nextCursor' => null];
        }

        $tz = new DateTimeZone($tzid);
        $utc = new DateTimeZone('UTC');
        $now = ($nowUtc ?? new DateTimeImmutable('now', $utc))->setTimezone($utc);
        $startStr = $startUtc->setTimezone($utc)->format(DATE_ATOM);
        $endStr = $endUtc->setTimezone($utc)->format(DATE_ATOM);
        $fetchLimit = max(1, min(200, $limit)) + 1;

        $companyScopeArr = self::pgUuidArray($scopeGrant->companyScopeIds);
        $deptIds = is_array($scopeGrant->departmentPlan['ids'] ?? null) ? $scopeGrant->departmentPlan['ids'] : [];
        $deptIdsArr = self::pgUuidArray($deptIds);
        $includeMemberGroup = ($scopeGrant->condition['include_member_of_group'] ?? false) === true
            && $visibility->memberGroupIds !== [];
        $memberGroupArr = self::pgUuidArray($visibility->memberGroupIds);
        $assigneeOnly = ($scopeGrant->condition['task_assignee_only'] ?? false) === true;

        $bindings = [
            $grant->companyId,
            $companyScopeArr,
            $projectId,
            $projectId,
            $scopeMode,
            $scopeMode,
            $scopeGrant->actorId,
            $scopeMode,
            $scopeGrant->actorId,
            $scopeGrant->actorId,
            $scopeMode,
            $deptIdsArr,
            $includeMemberGroup,
            $memberGroupArr,
            $assigneeOnly,
            $scopeGrant->actorId,
            $canDueAt,
            $canEstimatedSeconds,
            $canEstimatedSeconds,
            $canDueAt,
            $includePlanned,
            $endStr,
            $canDueAt,
            $startStr,
            $endStr,
            $startStr,
            $cursor['start'] ?? null,
            $cursor['start'] ?? null,
            $cursor['id'] ?? null,
            $cursor['tieBreaker'] ?? null,
            $fetchLimit,
        ];

        $rows = $this->access->execute($grant, function (object $db) use ($bindings): array {
            if (!$db instanceof ConnectionInterface) {
                throw new \LogicException('Expected ConnectionInterface.');
            }
            $isV2 = (bool) $db->scalar("SELECT pg_catalog.to_regclass('tasks.tasks') IS NOT NULL", [], false);

            return $isV2
                ? $this->selectV2Window($db, $bindings)
                : $this->selectV1Window($db, $bindings);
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

    /**
     * @param list<mixed> $bindings
     * @return list<object>
     */
    private function selectV2Window(ConnectionInterface $db, array $bindings): array
    {
        return $db->select(<<<'SQL'
            WITH scoped_tasks AS (
                SELECT
                    r.id,
                    r.title,
                    r.status,
                    r.project_id,
                    r.version,
                    r.due_at,
                    r.planned_start_at,
                    COALESCE(NULLIF(r.estimated_seconds, 0), COALESCE(r.estimated_minutes, 0) * 60)::integer AS est_secs
                FROM tasks.tasks AS r
                WHERE r.company_id = ?::uuid
                  AND r.deleted_at IS NULL
                  AND r.company_id = ANY(?::uuid[])
                  AND (?::uuid IS NULL OR r.project_id = ?::uuid)
                  AND (
                      ?::text = 'all'
                      OR (?::text = 'own' AND r.assignee_id = ?::uuid)
                      OR (?::text = 'coassignee' AND (
                          r.assignee_id = ?::uuid
                          OR EXISTS (
                              SELECT 1 FROM tasks.task_coassignees AS c
                              WHERE c.company_id = r.company_id AND c.task_id = r.id AND c.user_id = ?::uuid
                          )
                      ))
                      OR (?::text = 'department' AND r.department_id = ANY(?::uuid[]))
                      OR (?::boolean AND EXISTS (
                          SELECT 1 FROM tasks.projects AS p
                          WHERE p.company_id = r.company_id AND p.id = r.project_id AND p.group_id = ANY(?::uuid[])
                      ))
                  )
                  AND (NOT ?::boolean OR r.assignee_id = ?::uuid)
            ),
            planned_candidates AS (
                SELECT
                    t.id,
                    t.title,
                    t.status,
                    t.project_id,
                    t.version,
                    CASE WHEN ?::boolean THEN t.due_at ELSE NULL::timestamptz END AS due_at,
                    t.planned_start_at,
                    CASE WHEN ?::boolean THEN t.est_secs ELSE NULL::integer END AS estimated_seconds,
                    CASE
                        WHEN ?::boolean AND t.est_secs > 0 THEN t.planned_start_at + pg_catalog.make_interval(secs => t.est_secs)
                        WHEN ?::boolean THEN t.due_at
                        ELSE NULL::timestamptz
                    END AS planned_end
                FROM scoped_tasks AS t
                WHERE ?::boolean
                  AND t.planned_start_at IS NOT NULL
                  AND t.planned_start_at < ?::timestamptz
            ),
            window_items AS (
                SELECT
                    t.id,
                    t.title,
                    t.status,
                    t.project_id,
                    t.version,
                    t.due_at,
                    NULL::timestamptz AS planned_start_at,
                    NULL::integer AS estimated_seconds,
                    t.due_at AS item_start,
                    t.due_at AS item_end,
                    'task_due'::text AS item_kind
                FROM scoped_tasks AS t
                WHERE ?::boolean
                  AND t.due_at IS NOT NULL
                  AND t.due_at >= ?::timestamptz
                  AND t.due_at < ?::timestamptz
                UNION ALL
                SELECT
                    p.id,
                    p.title,
                    p.status,
                    p.project_id,
                    p.version,
                    p.due_at,
                    p.planned_start_at,
                    p.estimated_seconds,
                    p.planned_start_at AS item_start,
                    p.planned_end AS item_end,
                    'task_planned'::text AS item_kind
                FROM planned_candidates AS p
                WHERE p.planned_end IS NOT NULL
                  AND p.planned_end > p.planned_start_at
                  AND p.planned_end > ?::timestamptz
            )
            SELECT *
            FROM window_items AS w
            WHERE (?::timestamptz IS NULL OR (w.item_start, w.id, w.item_kind) > (?::timestamptz, ?::uuid, ?::text))
            ORDER BY w.item_start ASC, w.id ASC, w.item_kind ASC
            LIMIT ?
            SQL, $bindings, false);
    }

    /**
     * @param list<mixed> $bindings
     * @return list<object>
     */
    private function selectV1Window(ConnectionInterface $db, array $bindings): array
    {
        return $db->select(<<<'SQL'
            WITH scoped_tasks AS (
                SELECT
                    r.id,
                    r.title,
                    r.status,
                    r.project_id,
                    r.version,
                    r.due_at,
                    r.planned_start_at,
                    (COALESCE(r.estimated_minutes, 0) * 60)::integer AS est_secs
                FROM tasks.tsk_tasks AS r
                WHERE r.company_id = ?::uuid
                  AND r.deleted_at IS NULL
                  AND r.company_id = ANY(?::uuid[])
                  AND (?::uuid IS NULL OR r.project_id = ?::uuid)
                  AND (
                      ?::text = 'all'
                      OR (?::text = 'own' AND r.assignee_id = ?::uuid)
                      OR (?::text = 'coassignee' AND (
                          r.assignee_id = ?::uuid
                          OR EXISTS (
                              SELECT 1 FROM tasks.tsk_task_coassignees AS c
                              WHERE c.company_id = r.company_id AND c.task_id = r.id AND c.user_id = ?::uuid
                          )
                      ))
                      OR (?::text = 'department' AND r.department_id = ANY(?::uuid[]))
                      OR (?::boolean AND EXISTS (
                          SELECT 1 FROM tasks.tsk_projects AS p
                          WHERE p.company_id = r.company_id AND p.id = r.project_id AND p.group_id = ANY(?::uuid[])
                      ))
                  )
                  AND (NOT ?::boolean OR r.assignee_id = ?::uuid)
            ),
            planned_candidates AS (
                SELECT
                    t.id,
                    t.title,
                    t.status,
                    t.project_id,
                    t.version,
                    CASE WHEN ?::boolean THEN t.due_at ELSE NULL::timestamptz END AS due_at,
                    t.planned_start_at,
                    CASE WHEN ?::boolean THEN t.est_secs ELSE NULL::integer END AS estimated_seconds,
                    CASE
                        WHEN ?::boolean AND t.est_secs > 0 THEN t.planned_start_at + pg_catalog.make_interval(secs => t.est_secs)
                        WHEN ?::boolean THEN t.due_at
                        ELSE NULL::timestamptz
                    END AS planned_end
                FROM scoped_tasks AS t
                WHERE ?::boolean
                  AND t.planned_start_at IS NOT NULL
                  AND t.planned_start_at < ?::timestamptz
            ),
            window_items AS (
                SELECT
                    t.id,
                    t.title,
                    t.status,
                    t.project_id,
                    t.version,
                    t.due_at,
                    NULL::timestamptz AS planned_start_at,
                    NULL::integer AS estimated_seconds,
                    t.due_at AS item_start,
                    t.due_at AS item_end,
                    'task_due'::text AS item_kind
                FROM scoped_tasks AS t
                WHERE ?::boolean
                  AND t.due_at IS NOT NULL
                  AND t.due_at >= ?::timestamptz
                  AND t.due_at < ?::timestamptz
                UNION ALL
                SELECT
                    p.id,
                    p.title,
                    p.status,
                    p.project_id,
                    p.version,
                    p.due_at,
                    p.planned_start_at,
                    p.estimated_seconds,
                    p.planned_start_at AS item_start,
                    p.planned_end AS item_end,
                    'task_planned'::text AS item_kind
                FROM planned_candidates AS p
                WHERE p.planned_end IS NOT NULL
                  AND p.planned_end > p.planned_start_at
                  AND p.planned_end > ?::timestamptz
            )
            SELECT *
            FROM window_items AS w
            WHERE (?::timestamptz IS NULL OR (w.item_start, w.id, w.item_kind) > (?::timestamptz, ?::uuid, ?::text))
            ORDER BY w.item_start ASC, w.id ASC, w.item_kind ASC
            LIMIT ?
            SQL, $bindings, false);
    }

    /** @param list<string> $values */
    private static function pgUuidArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $value): string => '"'.addcslashes($value, "\\\"").'"', $values)).'}';
    }
}
