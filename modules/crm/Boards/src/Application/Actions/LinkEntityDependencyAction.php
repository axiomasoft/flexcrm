<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

use DateTimeImmutable;
use Exception;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Contracts\EntityDependencyRepository;
use FlexCrm\Modules\Boards\Domain\Entities\EntityDependency;
use FlexCrm\Modules\Boards\Domain\Services\DependencyCycleGuard;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'boards.dependencies.link',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Link an FS/SS/FF/SF Gantt entity dependency with DAG cycle guard and WorkCalendarReader lag calculation',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/boards/dependencies', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/boards/dependencies/link', allowedCallers: ['crm', 'ai'], mutation: true)]
#[RequiresPermission('boards.card.move')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'boards.core.enabled')]
final readonly class LinkEntityDependencyAction
{
    public function __construct(
        private EntityDependencyRepository $dependencies,
        private DependencyCycleGuard $cycleGuard,
    ) {}

    #[\NoDiscard]
    public function execute(LinkEntityDependencyInput $in, OperationContext $ctx): LinkEntityDependencyOutput
    {
        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.active_company_required', 'Active company context is required.');
        }

        $companyId = $ctx->activeCompanyId->value;
        $candidate = new EntityDependency(
            id: UuidV7::generate(),
            companyId: $companyId,
            predecessorType: strtolower(trim($in->predecessorType)),
            predecessorId: strtolower(trim($in->predecessorId)),
            successorType: strtolower(trim($in->successorType)),
            successorId: strtolower(trim($in->successorId)),
            depType: strtoupper(trim($in->depType)),
            lagWorkMinutes: $in->lagWorkMinutes,
        );

        $existingGraph = $this->dependencies->listCompanyGraph($companyId);
        $this->cycleGuard->assertAcyclic($existingGraph, $candidate);

        $saved = $this->dependencies->upsertDependency($candidate);

        $constrainedBoundary = null;
        $earliestIso = null;

        if ($in->predecessorStartIso !== null && $in->predecessorFinishIso !== null) {
            try {
                $predStart = new DateTimeImmutable($in->predecessorStartIso);
                $predFinish = new DateTimeImmutable($in->predecessorFinishIso);
            } catch (Exception) {
                throw new DomainProblem(
                    ProblemCategory::Validation,
                    'boards.invalid_schedule_timestamp',
                    'Invalid ISO-8601 predecessor timestamps.',
                );
            }

            $constraint = $this->cycleGuard->calculateSuccessorConstraint(
                dependency: $saved,
                predecessorStart: $predStart,
                predecessorFinish: $predFinish,
                companyId: $companyId,
            );
            $constrainedBoundary = $constraint['constrainedBoundary'];
            $earliestIso = $constraint['earliestAt']->format(DateTimeImmutable::ATOM);
        }

        return new LinkEntityDependencyOutput(
            dependencyId: $saved->id,
            predecessorType: $saved->predecessorType,
            predecessorId: $saved->predecessorId,
            successorType: $saved->successorType,
            successorId: $saved->successorId,
            depType: $saved->depType,
            lagWorkMinutes: $saved->lagWorkMinutes,
            constrainedBoundary: $constrainedBoundary,
            earliestSuccessorIso: $earliestIso,
        );
    }
}
