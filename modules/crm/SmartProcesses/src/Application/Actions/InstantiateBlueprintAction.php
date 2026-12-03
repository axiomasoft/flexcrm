<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Application\Services\BlueprintInstantiationService;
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
 * Instantiates a stored blueprint by resolving role bindings, DAG topological order,
 * RRULE recurrence, and work-day due dates through `BlueprintInstantiationService` (`WorkCalendarReader`).
 */
#[Operation(
    id: 'constructors.blueprints.instantiate',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Instantiate a task or project blueprint using work calendar offsets and role bindings.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/constructors/blueprints/{blueprintId}/instantiate', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/constructors/blueprints/instantiate', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'constructors_instantiate_task_template',
    description: 'Instantiate a task_template or project_template blueprint into scheduled tasks respecting the work calendar.',
)]
#[RequiresPermission('smart_process.blueprint.instantiate')]
#[RequiresEntitlement(featureKey: 'smart_process.core.enabled', appSlot: 'plan:base')]
final readonly class InstantiateBlueprintAction
{
    public function __construct(
        private BlueprintRepository $blueprints,
        private BlueprintInstantiationService $instantiationService = new BlueprintInstantiationService(),
    ) {}

    #[\NoDiscard]
    public function execute(InstantiateBlueprintInput $input, OperationContext $ctx): InstantiateBlueprintOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'smart_process.active_company_required',
            detail: 'Instantiating a blueprint requires an active company.',
        );

        $row = $this->blueprints->findById($companyId, $input->blueprintId);
        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'smart_process.blueprint_not_found',
                detail: sprintf('Blueprint "%s" was not found.', $input->blueprintId),
            );
        }
        $blueprint = Blueprint::fromRow($row);

        $bindings = self::decodeBindings($input->roleBindingsJson);
        $plan = $this->instantiationService->instantiate(
            blueprint: $blueprint,
            companyId: $companyId,
            anchorDateIso: $input->anchorDateIso,
            roleBindings: $bindings,
        );

        return new InstantiateBlueprintOutput(
            blueprintId: $plan['blueprint_id'],
            blueprintKind: $plan['blueprint_kind'],
            anchorDate: $plan['anchor_date'],
            recurrenceRrule: $plan['recurrence_rrule'],
            tasks: $plan['tasks'],
            dagEdges: $plan['dag_edges'],
        );
    }

    /**
     * @return array<string, string>
     */
    private static function decodeBindings(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: 'roleBindingsJson must be valid JSON.',
                previous: $e,
            );
        }

        if (! is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_json_payload',
                detail: 'roleBindingsJson must be a JSON object mapping role slots to user UUIDs.',
            );
        }

        $bindings = [];
        foreach ($decoded as $slot => $userId) {
            if (! is_string($slot) || ! is_string($userId)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_json_payload',
                    detail: 'roleBindingsJson entries must map string role slots to string user UUIDs.',
                );
            }
            $bindings[$slot] = trim($userId);
        }

        return $bindings;
    }
}
