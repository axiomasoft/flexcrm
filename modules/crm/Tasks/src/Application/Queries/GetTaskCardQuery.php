<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetTaskCardInput
{
    public function __construct(
        #[FromRoute('taskId')]
        public string $taskId,
    ) {}
}

final readonly class BoardPositionItemOutput
{
    public function __construct(
        public string $boardId,
        public string $columnId,
        public string $rankKey,
        public ?string $sprintId,
    ) {}
}

final readonly class GetTaskCardOutput
{
    /**
     * @param list<BoardPositionItemOutput> $boardPositions
     * @param list<string> $flsMaskedFields
     */
    public function __construct(
        public string $taskId,
        public string $title,
        public ?string $description,
        public string $status,
        public int $priority,
        public ?string $projectId,
        public ?string $sprintId,
        public ?string $stageId,
        public string $creatorUserId,
        public ?string $assigneeUserId,
        public ?string $plannedStartAtIso8601,
        public ?string $dueAtIso8601,
        public int $estimatedSeconds,
        public int $loggedSeconds,
        public int $version,
        public array $boardPositions,
        public array $flsMaskedFields = [],
    ) {}
}

#[Operation(
    id: 'tasks.tasks.get_card',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Get a task card with FLS projection and independent board card positions (boards.board_card_positions)',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/{taskId}')]
#[ExposeWire(path: '/internal/v1/tasks/tasks/get-card', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'tasks_get_task_card',
    description: 'Get task card details, FLS-projected fields, and independent positions across project/personal boards.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.core.enabled')]
#[RequiresPermission('tasks.task.view', resourceParam: 'taskId', entityType: 'tasks.task')]
final readonly class GetTaskCardQuery
{
    /**
     * @param (Closure(OperationContext): array{hidden: list<string>, masked: list<string>})|null $flsPolicyResolver
     */
    public function __construct(
        private TaskRepository $tasks,
        private ?Closure $flsPolicyResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetTaskCardInput $in, OperationContext $ctx): GetTaskCardOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Reading a task card requires an active company.',
        );

        $taskId = strtolower(trim($in->taskId));
        $task = $this->tasks->findById($companyId, $taskId);
        if ($task === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'tasks.task_not_found',
                detail: sprintf('Task "%s" was not found.', $taskId),
                context: ['task_id' => $taskId],
            );
        }

        $fls = $this->flsPolicyResolver !== null
            ? ($this->flsPolicyResolver)($ctx)
            : ['hidden' => [], 'masked' => []];

        $hidden = array_fill_keys($fls['hidden'], true);
        $masked = array_fill_keys($fls['masked'], true);
        $appliedMasks = [];

        $description = $task->description;
        if (isset($hidden['description'])) {
            $description = null;
            $appliedMasks[] = 'description';
        } elseif (isset($masked['description']) && $description !== null) {
            $description = '[MASKED]';
            $appliedMasks[] = 'description';
        }

        $assignee = $task->assigneeUserId;
        if (isset($hidden['assignee_user_id'])) {
            $assignee = null;
            $appliedMasks[] = 'assignee_user_id';
        } elseif (isset($masked['assignee_user_id']) && $assignee !== null) {
            $assignee = '***';
            $appliedMasks[] = 'assignee_user_id';
        }

        $estimated = $task->estimatedSeconds->seconds;
        if (isset($hidden['estimated_seconds'])) {
            $estimated = 0;
            $appliedMasks[] = 'estimated_seconds';
        }

        $logged = $task->loggedSeconds->seconds;
        if (isset($hidden['logged_seconds'])) {
            $logged = 0;
            $appliedMasks[] = 'logged_seconds';
        }

        $positions = array_map(
            static fn (array $pos): BoardPositionItemOutput => new BoardPositionItemOutput(
                boardId: $pos['board_id'],
                columnId: $pos['column_id'],
                rankKey: $pos['rank_key'],
                sprintId: $pos['sprint_id'],
            ),
            $this->tasks->findBoardPositions($companyId, $task->id),
        );

        return new GetTaskCardOutput(
            taskId: $task->id,
            title: isset($hidden['title']) ? '[REDACTED]' : $task->title,
            description: $description,
            status: $task->status->value,
            priority: $task->priority,
            projectId: $task->projectId,
            sprintId: $task->sprintId,
            stageId: $task->stageId,
            creatorUserId: $task->creatorUserId,
            assigneeUserId: $assignee,
            plannedStartAtIso8601: $task->plannedStartAt?->format(DateTimeImmutable::ATOM),
            dueAtIso8601: $task->dueAt?->format(DateTimeImmutable::ATOM),
            estimatedSeconds: $estimated,
            loggedSeconds: $logged,
            version: $task->version,
            boardPositions: $positions,
            flsMaskedFields: array_values(array_unique([...$appliedMasks, ...$fls['hidden'], ...$fls['masked']])),
        );
    }
}
