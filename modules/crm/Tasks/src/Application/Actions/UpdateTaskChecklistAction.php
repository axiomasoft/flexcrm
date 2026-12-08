<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\ChecklistItem;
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

final readonly class ChecklistItemPatchInput
{
    public function __construct(
        public string $title,
        public bool $isCompleted = false,
        public bool $isMandatory = true,
        public int $sortOrder = 0,
        public ?string $itemId = null,
    ) {}
}

final readonly class UpdateTaskChecklistInput
{
    /**
     * @param list<ChecklistItemPatchInput> $items
     */
    public function __construct(
        #[FromRoute('taskId')]
        public string $taskId,
        public array $items,
    ) {}
}

final readonly class ChecklistItemOutput
{
    public function __construct(
        public string $itemId,
        public string $title,
        public bool $isCompleted,
        public bool $isMandatory,
        public int $sortOrder,
    ) {}
}

final readonly class UpdateTaskChecklistOutput
{
    /**
     * @param list<ChecklistItemOutput> $items
     */
    public function __construct(
        public string $taskId,
        public array $items,
        public int $incompleteMandatoryCount,
    ) {}
}

#[Operation(
    id: 'tasks.checklists.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Add, toggle, or update task checklist and DoD items',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/tasks/{taskId}/checklist')]
#[ExposeWire(path: '/internal/v1/tasks/checklists/update', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'tasks_manage_checklist',
    description: 'Manage task checklist and mandatory Definition-of-Done items.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.core.enabled')]
#[RequiresPermission('tasks.task.edit', resourceParam: 'taskId', entityType: 'tasks.task')]
final readonly class UpdateTaskChecklistAction
{
    public function __construct(
        private TaskRepository $tasks,
        private ChecklistRepository $checklists,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateTaskChecklistInput $in, OperationContext $ctx): UpdateTaskChecklistOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Updating a task checklist requires an active company.',
        );

        $taskId = strtolower(trim($in->taskId));
        $task = $this->tasks->findById($companyId, $taskId, forUpdate: true);
        if ($task === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'tasks.task_not_found',
                detail: sprintf('Task "%s" was not found.', $taskId),
                context: ['task_id' => $taskId],
            );
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $entities = [];
        foreach ($in->items as $idx => $itemIn) {
            $title = trim($itemIn->title);
            if ($title === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'tasks.invalid_checklist_item',
                    detail: 'Checklist item title must not be empty.',
                );
            }

            $entities[] = new ChecklistItem(
                id: $itemIn->itemId !== null && trim($itemIn->itemId) !== ''
                    ? strtolower(trim($itemIn->itemId))
                    : UuidV7::generate(),
                companyId: $companyId,
                taskId: $task->id,
                title: $title,
                isCompleted: $itemIn->isCompleted,
                isMandatory: $itemIn->isMandatory,
                completedByUserId: $itemIn->isCompleted ? $ctx->actorUserId->value : null,
                completedAt: $itemIn->isCompleted ? $now : null,
                sortOrder: $itemIn->sortOrder > 0 ? $itemIn->sortOrder : $idx,
            );
        }

        $saved = $this->checklists->saveItems($companyId, $task->id, $entities);

        return new UpdateTaskChecklistOutput(
            taskId: $task->id,
            items: array_map(
                static fn (ChecklistItem $item): ChecklistItemOutput => new ChecklistItemOutput(
                    itemId: $item->id,
                    title: $item->title,
                    isCompleted: $item->isCompleted,
                    isMandatory: $item->isMandatory,
                    sortOrder: $item->sortOrder,
                ),
                $saved->items,
            ),
            incompleteMandatoryCount: count($saved->incompleteMandatoryItems()),
        );
    }
}
