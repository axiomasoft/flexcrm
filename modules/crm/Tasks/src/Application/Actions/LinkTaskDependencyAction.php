<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use DateTimeImmutable;
use Exception;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Services\TaskDagCycleGuardService;
use FlexCrm\Modules\Tasks\Application\Services\WorkdayScheduleMathService;
use FlexCrm\Modules\Tasks\Domain\Contracts\DependencyGraphRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskDependency;
use FlexCrm\Modules\Tasks\Domain\Enums\DependencyType;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\LagWorkMinutes;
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

final readonly class LinkTaskDependencyInput
{
    public function __construct(
        #[FromRoute('taskId')]
        public string $taskId,
        public string $successorTaskId,
        public string $dependencyType = 'FS',
        public int $lagWorkMinutes = 0,
        public ?string $predecessorStartIso8601 = null,
        public ?string $predecessorFinishIso8601 = null,
    ) {}
}

final readonly class LinkTaskDependencyOutput
{
    public function __construct(
        public string $dependencyId,
        public string $predecessorTaskId,
        public string $successorTaskId,
        public string $dependencyType,
        public int $lagWorkMinutes,
        public ?string $constrainedBoundary,
        public ?string $earliestSuccessorIso8601,
    ) {}
}

#[Operation(
    id: 'tasks.dependencies.link',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Link FS/SS/FF/SF task dependency with DAG cycle guard and Calendar workday lag',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{taskId}/dependencies', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/tasks/dependencies/link', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'tasks_link_dependency',
    description: 'Link two tasks with FS/SS/FF/SF dependency, DAG cycle guard, and Calendar workday lag.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.dependencies.enabled')]
#[RequiresPermission('tasks.task.edit', resourceParam: 'taskId', entityType: 'tasks.task')]
final readonly class LinkTaskDependencyAction
{
    public function __construct(
        private TaskRepository $tasks,
        private DependencyGraphRepository $dependencies,
        private TaskDagCycleGuardService $cycleGuard,
        private ?WorkdayScheduleMathService $scheduleMath = null,
    ) {}

    #[\NoDiscard]
    public function execute(LinkTaskDependencyInput $in, OperationContext $ctx): LinkTaskDependencyOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Linking task dependencies requires an active company.',
        );

        $predecessorId = strtolower(trim($in->taskId));
        $successorId = strtolower(trim($in->successorTaskId));
        $depType = DependencyType::fromInput($in->dependencyType);
        $lag = LagWorkMinutes::fromInt($in->lagWorkMinutes);

        $this->cycleGuard->assertAcyclic($companyId, $predecessorId, $successorId);

        $predecessor = $this->tasks->findById($companyId, $predecessorId);
        $successor = $this->tasks->findById($companyId, $successorId);
        if ($predecessor === null || $successor === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'tasks.task_not_found',
                detail: 'Both predecessor and successor tasks must exist in the active company.',
            );
        }

        if ($predecessor->projectId !== $successor->projectId) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.dependency_project_mismatch',
                detail: 'Predecessor and successor tasks must belong to the same project.',
            );
        }

        $edge = new TaskDependency(
            id: UuidV7::generate(),
            companyId: $companyId,
            predecessorTaskId: $predecessor->id,
            successorTaskId: $successor->id,
            dependencyType: $depType,
            lagWorkMinutes: $lag,
            projectId: $predecessor->projectId,
        );

        $saved = $this->dependencies->upsertDependency($edge);

        $constrainedBoundary = null;
        $earliestIso = null;

        if ($this->scheduleMath !== null) {
            $predStart = $in->predecessorStartIso8601 !== null
                ? self::parseTimestamp($in->predecessorStartIso8601, 'predecessor_start_iso8601')
                : ($predecessor->plannedStartAt ?? $predecessor->createdAt);
            $predFinish = $in->predecessorFinishIso8601 !== null
                ? self::parseTimestamp($in->predecessorFinishIso8601, 'predecessor_finish_iso8601')
                : $predecessor->dueAt;

            if ($predStart !== null && $predFinish !== null) {
                $constraint = $this->scheduleMath->calculateDependencyConstraint(
                    dependencyType: $saved->dependencyType,
                    predecessorStart: $predStart,
                    predecessorFinish: $predFinish,
                    lag: $saved->lagWorkMinutes,
                    companyId: $companyId,
                );
                $constrainedBoundary = $constraint['constrainedBoundary'];
                $earliestIso = $constraint['earliestAt']->format(DateTimeImmutable::ATOM);
            }
        }

        return new LinkTaskDependencyOutput(
            dependencyId: $saved->id,
            predecessorTaskId: $saved->predecessorTaskId,
            successorTaskId: $saved->successorTaskId,
            dependencyType: $saved->dependencyType->value,
            lagWorkMinutes: $saved->lagWorkMinutes->minutes,
            constrainedBoundary: $constrainedBoundary,
            earliestSuccessorIso8601: $earliestIso,
        );
    }

    private static function parseTimestamp(string $iso, string $field): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($iso);
        } catch (Exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_timestamp',
                detail: sprintf('Field "%s" must be a valid ISO-8601 timestamp.', $field),
            );
        }
    }
}
