<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\Task;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SearchTasksInput
{
    public function __construct(
        #[FromQuery('query')]
        public ?string $query = null,
        #[FromQuery('project_id')]
        public ?string $projectId = null,
        #[FromQuery('status')]
        public ?string $status = null,
        #[FromQuery('assignee_user_id')]
        public ?string $assigneeUserId = null,
        #[FromQuery('filter_field')]
        public ?string $filterField = null,
        #[FromQuery('limit')]
        public int $limit = 50,
        #[FromQuery('after_id')]
        public ?string $afterId = null,
    ) {}
}

final readonly class SearchTaskItemOutput
{
    /**
     * @param list<string> $flsMaskedFields
     */
    public function __construct(
        public string $taskId,
        public string $title,
        public string $status,
        public int $priority,
        public ?string $projectId,
        public ?string $assigneeUserId,
        public ?string $dueAtIso8601,
        public int $estimatedSeconds,
        public int $loggedSeconds,
        public int $version,
        public array $flsMaskedFields = [],
    ) {}
}

final readonly class SearchTasksOutput
{
    /**
     * @param list<SearchTaskItemOutput> $items
     * @param list<string> $flsMaskedFields
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public array $flsMaskedFields = [],
    ) {}
}

#[Operation(
    id: 'tasks.tasks.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Search tasks visible in the active company scope with 4-contour FLS anti-oracle filtering',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks')]
#[ExposeWire(path: '/internal/v1/tasks/tasks/search', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'tasks_search_tasks',
    description: 'Search tasks visible to the actor with FLS anti-oracle filtering and cursor pagination.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.core.enabled')]
#[RequiresPermission('tasks.task.view')]
final readonly class SearchTasksQuery
{
    /**
     * @param (Closure(OperationContext): array{hidden: list<string>, masked: list<string>})|null $flsPolicyResolver
     */
    public function __construct(
        private TaskRepository $tasks,
        private ?Closure $flsPolicyResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(SearchTasksInput $in, OperationContext $ctx): SearchTasksOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Searching tasks requires an active company.',
        );

        $fls = $this->flsPolicyResolver !== null
            ? ($this->flsPolicyResolver)($ctx)
            : ['hidden' => [], 'masked' => []];

        // Anti-oracle FLS Contour 3: reject filtering/sorting on FLS-hidden fields before touching SQL
        if ($in->filterField !== null && in_array($in->filterField, $fls['hidden'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'tasks.fls_filter_forbidden',
                detail: sprintf('Filtering on FLS-restricted field "%s" is forbidden.', $in->filterField),
                context: ['field' => $in->filterField],
            );
        }

        if ($in->assigneeUserId !== null && in_array('assignee_user_id', $fls['hidden'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'tasks.fls_filter_forbidden',
                detail: 'Filtering on FLS-restricted field "assignee_user_id" is forbidden.',
                context: ['field' => 'assignee_user_id'],
            );
        }

        $limit = max(1, min(50, $in->limit));
        $rows = $this->tasks->search(
            companyId: $companyId,
            filters: [
                'query' => $in->query,
                'project_id' => $in->projectId !== null ? strtolower(trim($in->projectId)) : null,
                'status' => $in->status !== null ? strtolower(trim($in->status)) : null,
                'assignee_user_id' => $in->assigneeUserId !== null ? strtolower(trim($in->assigneeUserId)) : null,
            ],
            limit: $limit,
            afterId: $in->afterId !== null ? strtolower(trim($in->afterId)) : null,
        );

        $hiddenMap = array_fill_keys($fls['hidden'], true);
        $maskedMap = array_fill_keys($fls['masked'], true);
        $items = array_map(
            static fn (Task $t): SearchTaskItemOutput => self::projectTask($t, $hiddenMap, $maskedMap),
            $rows,
        );

        $nextCursor = count($items) === $limit ? $items[count($items) - 1]->taskId : null;

        return new SearchTasksOutput(
            items: $items,
            nextCursor: $nextCursor,
            flsMaskedFields: array_values(array_unique([...$fls['hidden'], ...$fls['masked']])),
        );
    }

    /**
     * @param array<string, true> $hidden
     * @param array<string, true> $masked
     */
    private static function projectTask(Task $task, array $hidden, array $masked): SearchTaskItemOutput
    {
        $appliedMasks = [];

        $assignee = $task->assigneeUserId;
        if (isset($hidden['assignee_user_id'])) {
            $assignee = null;
            $appliedMasks[] = 'assignee_user_id';
        } elseif (isset($masked['assignee_user_id']) && $assignee !== null) {
            $assignee = '***';
            $appliedMasks[] = 'assignee_user_id';
        }

        $dueAt = $task->dueAt?->format(\DateTimeImmutable::ATOM);
        if (isset($hidden['due_at'])) {
            $dueAt = null;
            $appliedMasks[] = 'due_at';
        } elseif (isset($masked['due_at']) && $dueAt !== null) {
            $dueAt = substr($dueAt, 0, 10).'T**';
            $appliedMasks[] = 'due_at';
        }

        return new SearchTaskItemOutput(
            taskId: $task->id,
            title: isset($hidden['title']) ? '[REDACTED]' : $task->title,
            status: $task->status->value,
            priority: $task->priority,
            projectId: $task->projectId,
            assigneeUserId: $assignee,
            dueAtIso8601: $dueAt,
            estimatedSeconds: isset($hidden['estimated_seconds']) ? 0 : $task->estimatedSeconds->seconds,
            loggedSeconds: isset($hidden['logged_seconds']) ? 0 : $task->loggedSeconds->seconds,
            version: $task->version,
            flsMaskedFields: $appliedMasks,
        );
    }
}
