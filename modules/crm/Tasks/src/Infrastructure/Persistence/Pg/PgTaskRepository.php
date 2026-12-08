<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldDefinition;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupDispatcher;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\SavedViewsModuleManifest;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Actions\SpawnTasksFromEventAction;
use FlexCrm\Modules\Tasks\Application\Services\RecurrenceMaterializerService;
use FlexCrm\Modules\Tasks\Application\Services\TaskDagCycleGuardService;
use FlexCrm\Modules\Tasks\Application\Services\WorkdayScheduleMathService;
use FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\DependencyGraphRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\KpiCalculator;
use FlexCrm\Modules\Tasks\Domain\Contracts\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\SprintRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TimeEntryRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Tasks\Domain\Entities\Checklist;
use FlexCrm\Modules\Tasks\Domain\Entities\ChecklistItem;
use FlexCrm\Modules\Tasks\Domain\Entities\Sprint;
use FlexCrm\Modules\Tasks\Domain\Entities\Task;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskTemplate;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Template\TemplateNode;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;
use FlexCrm\Modules\Tasks\Infrastructure\Calendar\CalendarModuleWorkReader;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\TasksSavedViewEntityExecutor;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use FlexCrm\Modules\Tasks\Infrastructure\Recurrence\RlanvinRruleEvaluator;
use FlexCrm\Modules\Tasks\Infrastructure\TasksModuleManifest;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use JsonException;
use stdClass;

/**
 * PostgreSQL 19 repository for `tasks.tsk_tasks`, `boards.board_card_positions` read projections,
 * and idempotent `ON CONFLICT DO SELECT` event spawning (`tasks.tsk_spawn_receipts`).
 */
final readonly class PgTaskRepository implements TaskRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function findById(string $companyId, string $taskId, bool $forUpdate = false): ?Task
    {
        $db = $this->connection();
        $sql = 'SELECT * FROM '.TaskTable::Tasks->qualified($db).'
                WHERE company_id = ?::uuid AND id = ?::uuid AND deleted_at IS NULL';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $db->selectOne($sql, [$companyId, $taskId], useReadPdo: ! $forUpdate);

        return $row !== null ? $this->hydrate($row) : null;
    }

    public function search(string $companyId, array $filters, int $limit = 50, ?string $afterId = null): array
    {
        $clampedLimit = max(1, min(50, $limit));
        $queryText = isset($filters['query']) && is_string($filters['query']) && trim($filters['query']) !== ''
            ? '%'.self::escapeLike(trim($filters['query'])).'%'
            : null;
        $projectId = isset($filters['project_id']) && is_string($filters['project_id']) ? strtolower(trim($filters['project_id'])) : null;
        $status = isset($filters['status']) && is_string($filters['status']) ? strtolower(trim($filters['status'])) : null;
        $assigneeId = isset($filters['assignee_user_id']) && is_string($filters['assignee_user_id']) ? strtolower(trim($filters['assignee_user_id'])) : null;

        $db = $this->connection();
        $table = TaskTable::Tasks->qualified($db);
        $rows = $db->select(
            "SELECT * FROM {$table}
             WHERE company_id = ?::uuid
               AND deleted_at IS NULL
               AND (?::text IS NULL OR title ILIKE ? ESCAPE '\\')
               AND (?::uuid IS NULL OR project_id = ?::uuid)
               AND (?::text IS NULL OR status = ?::text)
               AND (?::uuid IS NULL OR assignee_id = ?::uuid)
               AND (?::uuid IS NULL OR id > ?::uuid)
             ORDER BY id ASC
             LIMIT ?",
            [
                $companyId,
                $queryText,
                $queryText,
                $projectId,
                $projectId,
                $status,
                $status,
                $assigneeId,
                $assigneeId,
                $afterId,
                $afterId,
                $clampedLimit,
            ],
        );

        $tasks = [];
        foreach ($rows as $row) {
            $tasks[] = $this->hydrate($row);
        }

        return $tasks;
    }

    public function create(Task $task): Task
    {
        $customJson = json_encode(
            $task->customFields === [] ? (object) [] : $task->customFields,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $db = $this->connection();
        $row = $db->selectOne(
            'INSERT INTO '.TaskTable::Tasks->qualified($db).' (
                id, company_id, project_id, stage_id, sprint_id, parent_task_id, task_type_id,
                title, description, status, priority, requires_acceptance,
                author_id, assignee_id, planned_start_at, due_at,
                estimated_seconds, logged_seconds, custom_data, version
             ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                ?, ?, ?, ?, ?,
                ?::uuid, ?::uuid, ?::timestamptz, ?::timestamptz,
                ?, ?, ?::jsonb, ?
             ) RETURNING *',
            [
                $task->id,
                $task->companyId,
                $task->projectId,
                $task->stageId,
                $task->sprintId,
                $task->parentTaskId,
                $task->taskTypeId,
                $task->title,
                $task->description,
                $task->status->value,
                $task->priority,
                $task->requiresAcceptance,
                $task->creatorUserId,
                $task->assigneeUserId ?? $task->creatorUserId,
                $task->plannedStartAt?->format(DateTimeImmutable::ATOM),
                $task->dueAt?->format(DateTimeImmutable::ATOM),
                $task->estimatedSeconds->seconds,
                $task->loggedSeconds->seconds,
                $customJson,
                $task->version,
            ],
            false,
        );

        return $row !== null ? $this->hydrate($row) : $task;
    }

    public function updateWithOcc(Task $task, int $expectedVersion): Task
    {
        $customJson = json_encode(
            $task->customFields === [] ? (object) [] : $task->customFields,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $db = $this->connection();
        $row = $db->selectOne(
            'UPDATE '.TaskTable::Tasks->qualified($db).'
             SET title = ?,
                 description = ?,
                 priority = ?,
                 project_id = ?::uuid,
                 sprint_id = ?::uuid,
                 stage_id = ?::uuid,
                 assignee_id = ?::uuid,
                 planned_start_at = ?::timestamptz,
                 due_at = ?::timestamptz,
                 estimated_seconds = ?,
                 completed_at = ?::timestamptz,
                 custom_data = ?::jsonb,
                 updated_at = pg_catalog.clock_timestamp(),
                 version = version + 1
             WHERE company_id = ?::uuid
               AND id = ?::uuid
               AND version = ?
               AND deleted_at IS NULL
             RETURNING *',
            [
                $task->title,
                $task->description,
                $task->priority,
                $task->projectId,
                $task->sprintId,
                $task->stageId,
                $task->assigneeUserId ?? $task->creatorUserId,
                $task->plannedStartAt?->format(DateTimeImmutable::ATOM),
                $task->dueAt?->format(DateTimeImmutable::ATOM),
                $task->estimatedSeconds->seconds,
                $task->completedAt?->format(DateTimeImmutable::ATOM),
                $customJson,
                $task->companyId,
                $task->id,
                $expectedVersion,
            ],
            false,
        );

        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'tasks.version_conflict',
                detail: sprintf('Task "%s" version conflict (expected v%d).', $task->id, $expectedVersion),
                context: ['task_id' => $task->id, 'expected_version' => $expectedVersion],
            );
        }

        return $this->hydrate($row);
    }

    public function softDelete(string $companyId, string $taskId, int $expectedVersion): int
    {
        $db = $this->connection();
        $row = $db->selectOne(
            'UPDATE '.TaskTable::Tasks->qualified($db).'
             SET deleted_at = pg_catalog.clock_timestamp(),
                 updated_at = pg_catalog.clock_timestamp(),
                 version = version + 1
             WHERE company_id = ?::uuid
               AND id = ?::uuid
               AND version = ?
               AND deleted_at IS NULL
             RETURNING version',
            [$companyId, $taskId, $expectedVersion],
            false,
        );

        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'tasks.version_conflict',
                detail: sprintf('Task "%s" cannot be deleted at expected version v%d.', $taskId, $expectedVersion),
                context: ['task_id' => $taskId, 'expected_version' => $expectedVersion],
            );
        }

        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        return (int) ($data['version'] ?? ($expectedVersion + 1));
    }

    public function findBoardPositions(string $companyId, string $taskId): array
    {
        $rows = $this->connection()->select(
            "SELECT board_id, column_id, rank_key, sprint_id
             FROM boards.board_card_positions
             WHERE company_id = ?::uuid
               AND entity_type = 'tasks.task'
               AND entity_id = ?::uuid
             ORDER BY board_id ASC",
            [$companyId, $taskId],
        );

        $positions = [];
        foreach ($rows as $row) {
            $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);
            $positions[] = [
                'board_id' => (string) ($data['board_id'] ?? ''),
                'column_id' => (string) ($data['column_id'] ?? ''),
                'rank_key' => (string) ($data['rank_key'] ?? ''),
                'sprint_id' => isset($data['sprint_id']) && is_string($data['sprint_id']) ? $data['sprint_id'] : null,
            ];
        }

        return $positions;
    }

    public function spawnFromEventIdempotent(string $companyId, string $eventId, array $tasksToCreate): array
    {
        $preparedTasks = [];
        $plannedIds = [];
        foreach ($tasksToCreate as $task) {
            $taskId = $task->id !== '' ? $task->id : UuidV7::generate();
            $plannedIds[] = $taskId;
            $preparedTasks[] = $task->id !== '' ? $task : new Task(
                id: $taskId,
                companyId: $task->companyId,
                creatorUserId: $task->creatorUserId,
                title: $task->title,
                status: $task->status,
                priority: $task->priority,
                projectId: $task->projectId,
                sprintId: $task->sprintId,
                parentTaskId: $task->parentTaskId,
                stageId: $task->stageId,
                taskTypeId: $task->taskTypeId,
                assigneeUserId: $task->assigneeUserId,
                deptPath: $task->deptPath,
                description: $task->description,
                requiresAcceptance: $task->requiresAcceptance,
                plannedStartAt: $task->plannedStartAt,
                dueAt: $task->dueAt,
                completedAt: $task->completedAt,
                estimatedSeconds: $task->estimatedSeconds,
                loggedSeconds: $task->loggedSeconds,
                customFields: $task->customFields,
                version: $task->version,
                reworkCount: $task->reworkCount,
                createdAt: $task->createdAt,
                updatedAt: $task->updatedAt,
            );
        }
        $plannedJson = json_encode($plannedIds, JSON_THROW_ON_ERROR);

        $conn = $this->connection();
        $receipt = $conn->selectOne(
            'INSERT INTO tasks.tsk_spawn_receipts (company_id, event_id, spawned_task_ids)
             VALUES (?::uuid, ?::uuid, ?::jsonb)
             ON CONFLICT (company_id, event_id)
             DO SELECT FOR UPDATE
             RETURNING spawned_task_ids, (OLD.event_id IS NULL) AS inserted',
            [$companyId, $eventId, $plannedJson],
            false,
        );

        $receiptData = $receipt instanceof stdClass ? (array) $receipt : (is_array($receipt) ? $receipt : []);
        $inserted = (bool) ($receiptData['inserted'] ?? true);
        if (! $inserted) {
            $existingRaw = $receiptData['spawned_task_ids'] ?? '[]';
            $decoded = is_string($existingRaw) ? json_decode($existingRaw, true, 16, JSON_THROW_ON_ERROR) : $existingRaw;

            /** @var list<string> */
            return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
        }

        $createdIds = [];
        foreach ($preparedTasks as $task) {
            $created = $this->create($task);
            $createdIds[] = $created->id;
        }

        return $createdIds;
    }

    private function hydrate(mixed $row): Task
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        $rawCustom = $data['custom_data'] ?? ($data['custom_fields'] ?? '{}');
        $customFields = [];
        if (is_string($rawCustom) && $rawCustom !== '') {
            try {
                $decoded = json_decode($rawCustom, true, 32, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    /** @var array<string, mixed> $decoded */
                    $customFields = $decoded;
                }
            } catch (JsonException) {
                $customFields = [];
            }
        } elseif (is_array($rawCustom)) {
            /** @var array<string, mixed> $rawCustom */
            $customFields = $rawCustom;
        }

        $estSec = isset($data['estimated_seconds'])
            ? (int) $data['estimated_seconds']
            : (isset($data['estimated_minutes']) ? ((int) $data['estimated_minutes']) * 60 : 0);

        return new Task(
            id: (string) ($data['id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            creatorUserId: (string) ($data['author_id'] ?? ($data['creator_user_id'] ?? '')),
            title: (string) ($data['title'] ?? ''),
            status: TaskStatus::tryFrom((string) ($data['status'] ?? 'open')) ?? TaskStatus::Open,
            priority: max(1, min(4, (int) ($data['priority'] ?? 2) ?: 2)),
            projectId: isset($data['project_id']) && is_string($data['project_id']) ? $data['project_id'] : null,
            sprintId: isset($data['sprint_id']) && is_string($data['sprint_id']) ? $data['sprint_id'] : null,
            parentTaskId: isset($data['parent_task_id']) && is_string($data['parent_task_id']) ? $data['parent_task_id'] : null,
            stageId: isset($data['stage_id']) && is_string($data['stage_id']) ? $data['stage_id'] : null,
            taskTypeId: isset($data['task_type_id']) && is_string($data['task_type_id']) ? $data['task_type_id'] : null,
            assigneeUserId: isset($data['assignee_id']) && is_string($data['assignee_id'])
                ? $data['assignee_id']
                : (isset($data['assignee_user_id']) && is_string($data['assignee_user_id']) ? $data['assignee_user_id'] : null),
            deptPath: (string) ($data['dept_path'] ?? 'root'),
            description: isset($data['description']) && is_string($data['description']) ? $data['description'] : null,
            requiresAcceptance: (bool) ($data['requires_acceptance'] ?? false),
            plannedStartAt: isset($data['planned_start_at']) && is_string($data['planned_start_at'])
                ? new DateTimeImmutable($data['planned_start_at'])
                : null,
            dueAt: isset($data['due_at']) && is_string($data['due_at']) ? new DateTimeImmutable($data['due_at']) : null,
            completedAt: isset($data['completed_at']) && is_string($data['completed_at'])
                ? new DateTimeImmutable($data['completed_at'])
                : null,
            estimatedSeconds: DurationSeconds::fromInt(max(0, $estSec)),
            loggedSeconds: DurationSeconds::fromInt(max(0, (int) ($data['logged_seconds'] ?? 0))),
            customFields: $customFields,
            version: max(1, (int) ($data['version'] ?? 1)),
            reworkCount: max(0, (int) ($data['rework_count'] ?? 0)),
            createdAt: isset($data['created_at']) && is_string($data['created_at'])
                ? new DateTimeImmutable($data['created_at'])
                : null,
            updatedAt: isset($data['updated_at']) && is_string($data['updated_at'])
                ? new DateTimeImmutable($data['updated_at'])
                : null,
        );
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }

    /**
     * @param list<class-string> $operationClasses
     */
    public static function registerModule(Application $app, array $operationClasses): void
    {
        $app->singleton(TasksModuleManifest::class, static fn (): TasksModuleManifest => new TasksModuleManifest());

        $dbResolver = static fn (Application $c): Closure => static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant');
        $ctxResolver = static fn (Application $c): Closure => static fn (): ?OperationContext => $c->bound(OperationContext::class)
            ? ($c->make(OperationContext::class) instanceof OperationContext ? $c->make(OperationContext::class) : null)
            : null;

        $app->singleton(
            TasksSavedViewEntityExecutor::class,
            static fn (Application $c): TasksSavedViewEntityExecutor => new TasksSavedViewEntityExecutor($dbResolver($c)),
        );
        $app->tag([TasksSavedViewEntityExecutor::class], SavedViewsModuleManifest::EXECUTORS_TAG);

        $app->singleton(TaskRepository::class, static fn (Application $c): TaskRepository => new self($dbResolver($c)));
        $app->singleton(DependencyGraphRepository::class, static fn (Application $c): DependencyGraphRepository => new PgDependencyGraphRepository($dbResolver($c)));
        $app->singleton(TimeEntryRepository::class, static fn (Application $c): TimeEntryRepository => new PgTimeEntryRepository($dbResolver($c)));
        $app->singleton(KpiCalculator::class, static fn (Application $c): KpiCalculator => new PgKpiCalculator($dbResolver($c)));
        $app->singleton(WorkCalendarReader::class, static function (Application $c) use ($ctxResolver): WorkCalendarReader {
            $rangeQuery = $c->bound(CalendarModuleWorkReader::CALENDAR_RANGE_QUERY_CLASS)
                ? $c->make(CalendarModuleWorkReader::CALENDAR_RANGE_QUERY_CLASS)
                : null;
            $exceptions = $c->bound(CalendarModuleWorkReader::CALENDAR_EXCEPTIONS_BINDING)
                ? $c->make(CalendarModuleWorkReader::CALENDAR_EXCEPTIONS_BINDING)
                : null;

            return new CalendarModuleWorkReader(
                exceptionMinutesResolver: $exceptions instanceof Closure ? $exceptions : null,
                calendarRangeQuery: is_object($rangeQuery) || $rangeQuery instanceof Closure ? $rangeQuery : null,
                contextResolver: $ctxResolver($c),
            );
        });

        $app->singleton(ChecklistRepository::class, static fn (Application $c): ChecklistRepository => self::checklistRepository($dbResolver($c)));
        $app->singleton(SprintRepository::class, static fn (Application $c): SprintRepository => self::sprintRepository($dbResolver($c)));
        $app->singleton(TaskTemplateRepository::class, static fn (Application $c): TaskTemplateRepository => self::templateRepository($dbResolver($c)));
        $app->singleton(RecurrenceRepository::class, static fn (Application $c): RecurrenceRepository => RlanvinRruleEvaluator::recurrenceRepository($dbResolver($c)));
        $app->singleton(WakeupScheduler::class, static function (Application $c) use ($ctxResolver): WakeupScheduler {
            $dispatcher = $c->bound(WakeupDispatcher::class) ? $c->make(WakeupDispatcher::class) : null;

            return RlanvinRruleEvaluator::wakeupScheduler(
                $dispatcher instanceof WakeupDispatcher ? $dispatcher : null,
                $ctxResolver($c),
            );
        });

        $app->singleton(RlanvinRruleEvaluator::class);
        $app->singleton(TaskDagCycleGuardService::class);
        $app->singleton(WorkdayScheduleMathService::class, static function (Application $c): WorkdayScheduleMathService {
            $calendar = $c->make(WorkCalendarReader::class);

            return new WorkdayScheduleMathService(
                $calendar,
                $calendar instanceof CalendarModuleWorkReader ? $calendar->workMinutesInRange(...) : null,
            );
        });
        $app->singleton(RecurrenceMaterializerService::class, static function (Application $c): RecurrenceMaterializerService {
            $eval = $c->make(RlanvinRruleEvaluator::class);

            return new RecurrenceMaterializerService(
                wakeupScheduler: $c->make(WakeupScheduler::class),
                rruleValidator: static fn (string $rrule, string $tz): mixed => $eval->assertValidRrule($rrule, $tz),
                nextOccurrenceResolver: static fn (
                    string $rrule,
                    string $tz,
                    string $anchorDate,
                    string $wallTime,
                    DateTimeImmutable $notBeforeUtc,
                    ?string $untilDate,
                ): ?DateTimeImmutable => $eval->nextOccurrenceUtc($rrule, $tz, $anchorDate, $wallTime, $notBeforeUtc, $untilDate),
            );
        });
        $app->singleton(CreateTaskTemplateAction::class, static function (Application $c): CreateTaskTemplateAction {
            $eval = $c->make(RlanvinRruleEvaluator::class);

            return new CreateTaskTemplateAction(
                templates: $c->make(TaskTemplateRepository::class),
                cycleGuard: $c->make(TaskDagCycleGuardService::class),
                rruleValidator: static fn (string $rrule, string $tz): mixed => $eval->assertValidRrule($rrule, $tz),
            );
        });
        $app->singleton(SpawnTasksFromEventAction::class);

        foreach ($operationClasses as $operationClass) {
            if ($operationClass === CreateTaskTemplateAction::class) {
                continue;
            }
            $app->singleton($operationClass);
        }
    }

    public static function bootModule(Application $app): void
    {
        if (! $app->bound(InMemoryEntityFieldCatalog::class)) {
            return;
        }

        $catalog = $app->make(InMemoryEntityFieldCatalog::class);
        $catalog->registerEntity(
            EntityTypeKey::fromString('tasks.task'),
            'tasks.tsk_tasks',
            [
                new EntityFieldDefinition('title', 'title', 'text'),
                new EntityFieldDefinition('status', 'status', 'text'),
                new EntityFieldDefinition('priority', 'priority', 'bigint'),
                new EntityFieldDefinition('due_at', 'due_at', 'timestamptz'),
                new EntityFieldDefinition('assignee_id', 'assignee_id', 'uuid'),
                new EntityFieldDefinition('author_id', 'author_id', 'uuid'),
                new EntityFieldDefinition('department_id', 'department_id', 'uuid'),
                new EntityFieldDefinition('completed_at', 'completed_at', 'timestamptz'),
            ],
        );
    }

    /**
     * @param Closure(): ConnectionInterface $resolveDb
     */
    public static function checklistRepository(Closure $resolveDb): ChecklistRepository
    {
        return new class($resolveDb) implements ChecklistRepository {
            /** @param Closure(): ConnectionInterface $db */
            public function __construct(private readonly Closure $db) {}

            public function findByTask(string $companyId, string $taskId): Checklist
            {
                $db = ($this->db)();
                $rows = $db->select(
                    'SELECT * FROM '.TaskTable::ChecklistItems->qualified($db).' WHERE company_id = ?::uuid AND task_id = ?::uuid ORDER BY sort_order ASC, id ASC',
                    [$companyId, $taskId],
                );
                $items = [];
                foreach ($rows as $row) {
                    $d = $row instanceof stdClass ? (array) $row : (array) $row;
                    $items[] = new ChecklistItem(
                        id: (string) ($d['id'] ?? ''),
                        companyId: (string) ($d['company_id'] ?? $companyId),
                        taskId: (string) ($d['task_id'] ?? $taskId),
                        title: (string) ($d['title'] ?? ''),
                        isCompleted: (bool) ($d['is_completed'] ?? false),
                        isMandatory: (bool) ($d['is_mandatory'] ?? true),
                        completedByUserId: isset($d['completed_by_user_id']) && is_string($d['completed_by_user_id']) ? $d['completed_by_user_id'] : null,
                        completedAt: isset($d['completed_at']) && is_string($d['completed_at']) ? new DateTimeImmutable($d['completed_at']) : null,
                        sortOrder: (int) ($d['sort_order'] ?? 0),
                    );
                }

                return new Checklist($taskId, $companyId, $items);
            }

            public function saveItems(string $companyId, string $taskId, array $items): Checklist
            {
                $conn = ($this->db)();
                $conn->statement('DELETE FROM tasks.tsk_checklist_items WHERE company_id = ?::uuid AND task_id = ?::uuid', [$companyId, $taskId]);
                foreach ($items as $item) {
                    $conn->statement(
                        'INSERT INTO tasks.tsk_checklist_items (id, company_id, task_id, title, is_completed, is_mandatory, completed_by_user_id, completed_at, sort_order)
                         VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?::uuid, ?::timestamptz, ?)',
                        [$item->id, $companyId, $taskId, $item->title, $item->isCompleted, $item->isMandatory, $item->completedByUserId, $item->completedAt?->format(DateTimeImmutable::ATOM), $item->sortOrder],
                    );
                }

                return new Checklist($taskId, $companyId, $items);
            }
        };
    }

    /**
     * @param Closure(): ConnectionInterface $resolveDb
     */
    public static function sprintRepository(Closure $resolveDb): SprintRepository
    {
        return new class($resolveDb) implements SprintRepository {
            /** @param Closure(): ConnectionInterface $db */
            public function __construct(private readonly Closure $db) {}

            public function findById(string $companyId, string $sprintId): ?Sprint
            {
                $row = ($this->db)()->selectOne('SELECT * FROM tasks.tsk_sprints WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1', [$companyId, $sprintId]);

                return $row !== null ? self::hydrate($row) : null;
            }

            public function findActiveByProject(string $companyId, string $projectId): ?Sprint
            {
                $row = ($this->db)()->selectOne("SELECT * FROM tasks.tsk_sprints WHERE company_id = ?::uuid AND project_id = ?::uuid AND status = 'active' LIMIT 1", [$companyId, $projectId]);

                return $row !== null ? self::hydrate($row) : null;
            }

            private static function hydrate(mixed $row): Sprint
            {
                $d = $row instanceof stdClass ? (array) $row : (array) $row;

                return new Sprint(
                    id: (string) ($d['id'] ?? ''),
                    companyId: (string) ($d['company_id'] ?? ''),
                    projectId: (string) ($d['project_id'] ?? ''),
                    name: (string) ($d['name'] ?? ''),
                    status: (string) ($d['status'] ?? 'planned'),
                    startsAt: new DateTimeImmutable((string) ($d['starts_at'] ?? 'now')),
                    endsAt: new DateTimeImmutable((string) ($d['ends_at'] ?? 'now')),
                    goal: isset($d['goal']) && is_string($d['goal']) ? $d['goal'] : null,
                );
            }
        };
    }

    /**
     * @param Closure(): ConnectionInterface $resolveDb
     */
    public static function templateRepository(Closure $resolveDb): TaskTemplateRepository
    {
        return new class($resolveDb) implements TaskTemplateRepository {
            /** @param Closure(): ConnectionInterface $db */
            public function __construct(private readonly Closure $db) {}

            public function findById(string $companyId, string $templateId): ?TaskTemplate
            {
                $conn = ($this->db)();
                $row = $conn->selectOne('SELECT * FROM '.TaskTable::Templates->qualified($conn).' WHERE company_id = ?::uuid AND id = ?::uuid AND archived_at IS NULL LIMIT 1', [$companyId, $templateId]);
                if ($row === null) {
                    return null;
                }
                $d = $row instanceof stdClass ? (array) $row : (array) $row;
                $childRows = $conn->select('SELECT * FROM '.TaskTable::TemplateChildren->qualified($conn).' WHERE company_id = ?::uuid AND template_id = ?::uuid ORDER BY node_key ASC', [$companyId, $templateId]);
                $nodes = [];
                $usesMinuteOffsets = false;
                /** @var list<array{from: string, to: string, dependency_type?: string, lag_work_minutes?: int}> $edges */
                $edges = json_decode((string) ($d['dag_edges_json'] ?? '[]'), true, 16, JSON_THROW_ON_ERROR);
                foreach ($childRows as $cRow) {
                    $cd = (array) $cRow;
                    $entries = json_decode((string) $cd['intra_dependencies_json'], true, 16, JSON_THROW_ON_ERROR);
                    $meta = null;
                    $dependencies = [];
                    if (!is_array($entries) || !array_is_list($entries)) {
                        throw TaskRuleViolation::invalidInput('Invalid persisted template dependencies.', 'validation_failed');
                    }
                    foreach ($entries as $entry) {
                        if (is_array($entry) && ($entry['kind'] ?? null) === 'node_meta') {
                            $meta = $entry;
                            continue;
                        }
                        if (is_array($entry) && array_key_exists('kind', $entry)) {
                            throw TaskRuleViolation::invalidInput('Invalid persisted template dependencies.', 'validation_failed');
                        }
                        $dependencies[] = $entry;
                    }
                    if ($meta === null || $dependencies !== []) {
                        $node = TemplateNode::fromArray(array_replace($cd, ['intra_dependencies_json' => $dependencies]));
                        foreach ($node->dependencies as $edge) {
                            $edges[] = [
                                'from' => $edge['predecessor_node_key'],
                                'to' => $node->key,
                                'dependency_type' => $edge['dependency_type'],
                                'lag_work_minutes' => $edge['lag_minutes'],
                            ];
                        }
                    }
                    $usesMinuteOffsets = $usesMinuteOffsets || $meta === null;
                    $startMin = (int) $cd['relative_start_offset_min'];
                    $nodes[] = [
                        'node_key' => (string) ($cd['node_key'] ?? ''),
                        'title' => (string) ($cd['title'] ?? ''),
                        'parent_node_key' => isset($cd['parent_node_key']) && is_string($cd['parent_node_key']) ? $cd['parent_node_key'] : null,
                        'role_slot' => isset($meta['role_slot']) && is_string($meta['role_slot']) ? $meta['role_slot'] : null,
                        'relative_offset_workdays' => isset($meta['relative_offset_workdays'])
                            ? max(0, (int) $meta['relative_offset_workdays'])
                            : 0,
                        'relative_start_offset_min' => $startMin,
                        'relative_due_offset_min' => (int) $cd['relative_due_offset_min'],
                        ...($meta === null ? ['calendar_mode' => $cd['calendar_mode']] : []),
                        'estimated_seconds' => max(0, (int) ($meta['estimated_seconds'] ?? 0)),
                        'requires_acceptance' => (bool) ($meta['requires_acceptance'] ?? false),
                    ];
                }

                /** @var array<string, string> $bindings */
                $bindings = json_decode((string) ($d['role_bindings_json'] ?? '{}'), true) ?: [];

                return new TaskTemplate(
                    id: (string) ($d['id'] ?? $templateId),
                    companyId: (string) ($d['company_id'] ?? $companyId),
                    title: (string) ($d['title'] ?? ''),
                    authorUserId: (string) ($d['author_id'] ?? ''),
                    nodes: $nodes,
                    roleBindings: $bindings,
                    dagEdges: $edges,
                    recurrenceRrule: isset($d['recurrence_rrule']) && is_string($d['recurrence_rrule']) ? $d['recurrence_rrule'] : null,
                    version: (int) ($d['version'] ?? 1),
                    usesMinuteOffsets: $usesMinuteOffsets,
                );
            }

            public function save(TaskTemplate $template): TaskTemplate
            {
                $conn = ($this->db)();

                return $conn->transaction(fn (): TaskTemplate => $this->insertTemplate($conn, $template));
            }

            private function insertTemplate(ConnectionInterface $conn, TaskTemplate $template): TaskTemplate
            {
                $nodes = $template->nodesParentFirst();
                $children = TaskTable::TemplateChildren->qualified($conn);
                $conn->statement(
                    'INSERT INTO '.TaskTable::Templates->qualified($conn).' (id, company_id, title, author_id, role_bindings_json, dag_edges_json, recurrence_rrule, version)
                     VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?::jsonb, ?::jsonb, ?, ?)',
                    [
                        $template->id,
                        $template->companyId,
                        $template->title,
                        $template->authorUserId,
                        json_encode($template->roleBindings === [] ? (object) [] : $template->roleBindings, JSON_THROW_ON_ERROR),
                        json_encode($template->dagEdges, JSON_THROW_ON_ERROR),
                        $template->recurrenceRrule,
                        $template->version,
                    ],
                );

                foreach ($nodes as $node) {
                    $workdays = max(0, (int) ($node['relative_offset_workdays'] ?? 0));
                    $startMin = (int) ($node['relative_start_offset_min'] ?? ($workdays * CalendarModuleWorkReader::DEFAULT_WORKDAY_MINUTES));
                    $dueMin = max($startMin, (int) ($node['relative_due_offset_min'] ?? $startMin));
                    $metaJson = json_encode([[
                        'kind' => 'node_meta',
                        'role_slot' => $node['role_slot'] ?? null,
                        'relative_offset_workdays' => $workdays,
                        'estimated_seconds' => max(0, (int) ($node['estimated_seconds'] ?? 0)),
                        'requires_acceptance' => (bool) ($node['requires_acceptance'] ?? false),
                    ]], JSON_THROW_ON_ERROR);

                    $conn->statement(
                        'INSERT INTO '.$children.' (
                            company_id, template_id, node_key, parent_node_key, title,
                            relative_start_offset_min, relative_due_offset_min, calendar_mode, intra_dependencies_json
                         ) VALUES (?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?, ?::jsonb)',
                        [
                            $template->companyId,
                            $template->id,
                            (string) $node['node_key'],
                            $node['parent_node_key'] ?? null,
                            (string) $node['title'],
                            $startMin,
                            $dueMin,
                            'business',
                            $metaJson,
                        ],
                    );
                }

                return $template;
            }
        };
    }
}
