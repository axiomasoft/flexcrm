<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Services\TaskDagCycleGuardService;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskDependency;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskTemplate;
use FlexCrm\Modules\Tasks\Domain\Enums\DependencyType;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\LagWorkMinutes;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class TemplateNodeSpecInput
{
    public function __construct(
        public string $nodeKey,
        public string $title,
        public ?string $parentNodeKey = null,
        public ?string $roleSlot = null,
        public int $relativeOffsetWorkdays = 0,
        public int $estimatedSeconds = 0,
        public bool $requiresAcceptance = false,
    ) {}
}

final readonly class TemplateDagEdgeSpecInput
{
    public function __construct(
        public string $fromNodeKey,
        public string $toNodeKey,
        public string $dependencyType = 'FS',
        public int $lagWorkMinutes = 0,
    ) {}
}

final readonly class TemplateRoleBindingInput
{
    public function __construct(
        public string $roleSlot,
        public string $userId,
    ) {}
}

final readonly class CreateTaskTemplateInput
{
    /**
     * @param list<TemplateNodeSpecInput> $nodes
     * @param list<TemplateDagEdgeSpecInput> $dagEdges
     * @param list<TemplateRoleBindingInput> $roleBindings
     */
    public function __construct(
        public string $title,
        public array $nodes,
        public array $dagEdges = [],
        public array $roleBindings = [],
        public ?string $recurrenceRrule = null,
    ) {}
}

final readonly class CreateTaskTemplateOutput
{
    public function __construct(
        public string $templateId,
        public string $title,
        public int $nodeCount,
        public int $edgeCount,
        public int $version,
    ) {}
}

#[Operation(
    id: 'tasks.templates.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Create a task template with roleBinding, dag_edges, and optional RRULE',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/templates', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/tasks/templates/create', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'tasks_create_task_template',
    description: 'Create a reusable task template supporting roleBinding, dag_edges, relativeOffset, and recurrence_rrule.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.core.enabled')]
#[RequiresPermission('tasks.template.create')]
final readonly class CreateTaskTemplateAction
{
    /**
     * @param (Closure(string, string): mixed)|null $rruleValidator
     */
    public function __construct(
        private TaskTemplateRepository $templates,
        private TaskDagCycleGuardService $cycleGuard = new TaskDagCycleGuardService(),
        private ?Closure $rruleValidator = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateTaskTemplateInput $in, OperationContext $ctx): CreateTaskTemplateOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Creating a task template requires an active company.',
        );

        $title = trim($in->title);
        if ($title === '' || strlen($title) > 255 || $in->nodes === [] || count($in->nodes) > 100) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_template',
                detail: 'Template requires a non-empty title (<=255) and 1..100 nodes.',
            );
        }

        if ($in->recurrenceRrule !== null && trim($in->recurrenceRrule) !== '') {
            self::validateRrule($in->recurrenceRrule, $this->rruleValidator);
        }

        $nodeKeys = [];
        $nodes = [];
        foreach ($in->nodes as $node) {
            $key = trim($node->nodeKey);
            if ($key === '' || isset($nodeKeys[$key])) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'tasks.invalid_template',
                    detail: sprintf('Duplicate or empty template node_key "%s".', $key),
                );
            }
            if ($node->relativeOffsetWorkdays < 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'tasks.invalid_relative_offset',
                    detail: 'Template node relativeOffsetWorkdays must be >= 0.',
                );
            }
            $est = DurationSeconds::fromInt($node->estimatedSeconds);
            $nodeKeys[$key] = true;
            $nodes[] = [
                'node_key' => $key,
                'title' => trim($node->title),
                'parent_node_key' => $node->parentNodeKey,
                'role_slot' => $node->roleSlot,
                'relative_offset_workdays' => $node->relativeOffsetWorkdays,
                'estimated_seconds' => $est->seconds,
                'requires_acceptance' => $node->requiresAcceptance,
            ];
        }

        $edges = [];
        $graphEdges = [];
        foreach ($in->dagEdges as $edge) {
            $from = trim($edge->fromNodeKey);
            $to = trim($edge->toNodeKey);
            if (! isset($nodeKeys[$from]) || ! isset($nodeKeys[$to])) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'tasks.invalid_template',
                    detail: sprintf('Template dag_edge "%s -> %s" references an unknown node_key.', $from, $to),
                );
            }
            $depType = DependencyType::fromInput($edge->dependencyType);
            $lag = LagWorkMinutes::fromInt($edge->lagWorkMinutes);
            $this->cycleGuard->assertAcyclic($companyId, $from, $to, $graphEdges);
            $graphEdges[] = new TaskDependency(
                id: UuidV7::generate(),
                companyId: $companyId,
                predecessorTaskId: $from,
                successorTaskId: $to,
                dependencyType: $depType,
                lagWorkMinutes: $lag,
            );
            $edges[] = [
                'from' => $from,
                'to' => $to,
                'dependency_type' => $depType->value,
                'lag_work_minutes' => $lag->minutes,
            ];
        }

        $bindings = [];
        foreach ($in->roleBindings as $binding) {
            $slot = trim($binding->roleSlot);
            $user = strtolower(trim($binding->userId));
            if ($slot !== '' && $user !== '') {
                $bindings[$slot] = $user;
            }
        }

        $template = new TaskTemplate(
            id: UuidV7::generate(),
            companyId: $companyId,
            title: $title,
            authorUserId: $ctx->actorUserId->value,
            nodes: $nodes,
            roleBindings: $bindings,
            dagEdges: $edges,
            recurrenceRrule: $in->recurrenceRrule !== null && trim($in->recurrenceRrule) !== ''
                ? trim($in->recurrenceRrule)
                : null,
            version: 1,
        );

        $saved = $this->templates->save($template);

        return new CreateTaskTemplateOutput(
            templateId: $saved->id,
            title: $saved->title,
            nodeCount: count($saved->nodes),
            edgeCount: count($saved->dagEdges),
            version: $saved->version,
        );
    }

    /**
     * @param (Closure(string, string): mixed)|null $rruleValidator
     */
    private static function validateRrule(string $rrule, ?Closure $rruleValidator): void
    {
        if ($rruleValidator !== null) {
            $rruleValidator($rrule, 'UTC');

            return;
        }

        $trimmed = trim($rrule);
        if (
            $trimmed === ''
            || strlen($trimmed) > 2048
            || preg_match('/(?:Z|TZID)/i', $trimmed) === 1
            || preg_match('/(?:^|;)FREQ=(?:YEARLY|MONTHLY|WEEKLY|DAILY|HOURLY|MINUTELY|SECONDLY)(?:;|$)/i', $trimmed) !== 1
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_rrule',
                detail: 'RRULE must be a valid RFC 5545 floating rule (1..2048 chars, without embedded Z or TZID).',
            );
        }
    }
}
