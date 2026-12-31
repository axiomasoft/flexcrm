<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\BlueprintRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\Blueprint;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;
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
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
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
            id: UuidV7::generate(),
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
