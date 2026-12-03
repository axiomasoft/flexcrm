<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\BlueprintRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\Blueprint;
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
use JsonException;

/**
 * Validates and persists a `task_template` or `project_template` Blueprint (with acyclic DAG proof).
 */
#[Operation(
    id: 'constructors.blueprints.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Create a reusable task or project template blueprint.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/constructors/blueprints', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/constructors/blueprints/create', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'constructors_create_task_template',
    description: 'Create a validated task_template or project_template blueprint with role bindings, DAG edges, and work-day offsets (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresPermission('smart_process.blueprint.manage')]
#[RequiresEntitlement(featureKey: 'smart_process.custom_create.enabled', appSlot: 'plan:base')]
final readonly class CreateBlueprintAction
{
    public function __construct(
        private BlueprintRepository $blueprints,
    ) {}

    #[\NoDiscard]
    public function execute(CreateBlueprintInput $input, OperationContext $ctx): CreateBlueprintOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Creating a blueprint requires an active company.',
        );

        try {
            $spec = json_decode($input->specJson, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_blueprint_spec',
                detail: 'specJson must be valid JSON.',
                previous: $e,
            );
        }

        if (! is_array($spec) || (array_is_list($spec) && $spec !== [])) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_blueprint_spec',
                detail: 'specJson must be a JSON object.',
            );
        }

        /** @var array<string, mixed> $specMap */
        $specMap = $spec;
        $blueprint = new Blueprint(
            id: UuidV7::generate()->toString(),
            companyId: $companyId,
            blueprintKind: $input->blueprintKind,
            title: trim($input->title),
            spec: $specMap,
        );

        $stored = Blueprint::fromRow($this->blueprints->insert($blueprint->toRow()));
        $tasks = is_array($stored->spec['tasks'] ?? null) ? $stored->spec['tasks'] : [];
        $edges = is_array($stored->spec['dag_edges'] ?? null) ? $stored->spec['dag_edges'] : [];

        return new CreateBlueprintOutput(
            blueprintId: $stored->id,
            blueprintKind: $stored->blueprintKind,
            title: $stored->title,
            tasksCount: count($tasks),
            dagEdgesCount: count($edges),
        );
    }
}
