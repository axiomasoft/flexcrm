<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use DateTimeImmutable;
use Exception;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Services\WorkdayScheduleMathService;
use FlexCrm\Modules\Tasks\Domain\Contracts\DependencyGraphRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\Task;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskDependency;
use FlexCrm\Modules\Tasks\Domain\Enums\DependencyType;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;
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

final readonly class RoleBindingOverrideInput
{
    public function __construct(
        public string $roleSlot,
        public string $userId,
    ) {}
}

final readonly class InstantiateTaskTemplateInput
{
    /**
     * @param list<RoleBindingOverrideInput> $roleBindings
     */
    public function __construct(
        #[FromRoute('templateId')]
        public string $templateId,
        public string $anchorAtIso8601,
        public ?string $projectId = null,
        public array $roleBindings = [],
    ) {}
}

final readonly class InstantiatedTaskItemOutput
{
    public function __construct(
        public string $nodeKey,
        public string $taskId,
        public string $title,
        public ?string $assigneeUserId,
        public string $dueAtIso8601,
    ) {}
}

final readonly class InstantiateTaskTemplateOutput
{
    /**
     * @param list<InstantiatedTaskItemOutput> $tasks
     */
    public function __construct(
        public string $templateId,
        public ?string $projectId,
        public ?string $recurrenceRrule,
        public array $tasks,
        public int $linkedDependenciesCount,
    ) {}
}

/**
 * Instantiates a task DAG from a template.
 *
 * Note on Wire callers: `workflows` is a first-party module hosted inside macro-cell `crm`,
 * and `ExposeWire::ALLOWED_CALLER_CELLS` only permits canonical macro-cell identifiers
 * (`central`, `crm`, `files`, `messenger`, `feed`, `ai`), so `allowedCallers: ['crm', 'ai']`
 * covers both `crm`/`workflows` and `ai` callers without failing `OperationDescriptor` validation.
 */
#[Operation(
    id: 'tasks.templates.instantiate',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Instantiate tasks from a template with roleBinding, dag_edges, and Calendar workday relativeOffset',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/templates/{templateId}/instantiate', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/tasks/templates/instantiate', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'tasks_instantiate_template',
    description: 'Instantiate a task hierarchy from a saved template resolving roleBinding, dag_edges, and workday relativeOffset.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.core.enabled')]
#[RequiresPermission('tasks.task.create')]
final readonly class InstantiateTaskTemplateAction
{
    public function __construct(
        private TaskTemplateRepository $templates,
        private TaskRepository $tasks,
        private DependencyGraphRepository $dependencies,
        private WorkdayScheduleMathService $scheduleMath,
    ) {}

    #[\NoDiscard]
    public function execute(InstantiateTaskTemplateInput $in, OperationContext $ctx): InstantiateTaskTemplateOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Instantiating a task template requires an active company.',
        );

        $templateId = strtolower(trim($in->templateId));
        $template = $this->templates->findById($companyId, $templateId);
        if ($template === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'tasks.template_not_found',
                detail: sprintf('Task template "%s" was not found.', $templateId),
                context: ['template_id' => $templateId],
            );
        }

        try {
            $anchor = new DateTimeImmutable($in->anchorAtIso8601);
        } catch (Exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_timestamp',
                detail: 'anchor_at_iso8601 must be a valid ISO-8601 timestamp.',
            );
        }

        $effectiveBindings = $template->roleBindings;
        foreach ($in->roleBindings as $override) {
            $slot = trim($override->roleSlot);
            $user = strtolower(trim($override->userId));
            if ($slot !== '' && $user !== '') {
                $effectiveBindings[$slot] = $user;
            }
        }

        $projectId = $in->projectId !== null && trim($in->projectId) !== ''
            ? strtolower(trim($in->projectId))
            : null;

        /** @var array<string, array<string, mixed>> $nodesByKey */
        $nodesByKey = [];
        /** @var list<string> $order */
        $order = [];
        foreach ($template->nodes as $node) {
            $key = (string) ($node['node_key'] ?? '');
            if ($key !== '') {
                $nodesByKey[$key] = $node;
                $order[] = $key;
            }
        }

        /** @var array<string, string> $createdTaskIdsByNode */
        $createdTaskIdsByNode = [];
        $instantiated = [];

        foreach ($order as $nodeKey) {
            $node = $nodesByKey[$nodeKey];
            $offsetWorkdays = max(0, (int) ($node['relative_offset_workdays'] ?? 0));
            $dueAt = $this->scheduleMath->addWorkDays($companyId, $anchor, $offsetWorkdays);

            $roleSlot = isset($node['role_slot']) && is_string($node['role_slot']) ? $node['role_slot'] : null;
            $assigneeId = $roleSlot !== null ? ($effectiveBindings[$roleSlot] ?? $ctx->actorUserId->value) : $ctx->actorUserId->value;

            $parentKey = isset($node['parent_node_key']) && is_string($node['parent_node_key']) ? $node['parent_node_key'] : null;
            $parentTaskId = $parentKey !== null ? ($createdTaskIdsByNode[$parentKey] ?? null) : null;

            $task = new Task(
                id: UuidV7::generate(),
                companyId: $companyId,
                creatorUserId: $ctx->actorUserId->value,
                title: (string) ($node['title'] ?? $nodeKey),
                status: TaskStatus::Open,
                priority: 2,
                projectId: $projectId,
                parentTaskId: $parentTaskId,
                assigneeUserId: $assigneeId,
                deptPath: $ctx->orgScopeLtree ?? 'root',
                requiresAcceptance: (bool) ($node['requires_acceptance'] ?? false),
                plannedStartAt: $anchor,
                dueAt: $dueAt,
                estimatedSeconds: DurationSeconds::fromInt(max(0, (int) ($node['estimated_seconds'] ?? 0))),
            );

            $savedTask = $this->tasks->create($task);
            $createdTaskIdsByNode[$nodeKey] = $savedTask->id;

            $instantiated[] = new InstantiatedTaskItemOutput(
                nodeKey: $nodeKey,
                taskId: $savedTask->id,
                title: $savedTask->title,
                assigneeUserId: $savedTask->assigneeUserId,
                dueAtIso8601: $dueAt->format(DateTimeImmutable::ATOM),
            );
        }

        $linkedEdges = 0;
        foreach ($template->dagEdges as $edge) {
            $fromKey = (string) ($edge['from'] ?? '');
            $toKey = (string) ($edge['to'] ?? '');
            if (! isset($createdTaskIdsByNode[$fromKey], $createdTaskIdsByNode[$toKey])) {
                continue;
            }
            $dep = new TaskDependency(
                id: UuidV7::generate(),
                companyId: $companyId,
                predecessorTaskId: $createdTaskIdsByNode[$fromKey],
                successorTaskId: $createdTaskIdsByNode[$toKey],
                dependencyType: DependencyType::fromInput((string) ($edge['dependency_type'] ?? 'FS')),
                lagWorkMinutes: LagWorkMinutes::fromInt((int) ($edge['lag_work_minutes'] ?? 0)),
                projectId: $projectId,
            );
            $ignored = $this->dependencies->upsertDependency($dep);
            unset($ignored);
            ++$linkedEdges;
        }

        return new InstantiateTaskTemplateOutput(
            templateId: $template->id,
            projectId: $projectId,
            recurrenceRrule: $template->recurrenceRrule,
            tasks: $instantiated,
            linkedDependenciesCount: $linkedEdges,
        );
    }
}
