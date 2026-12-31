<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(
    id: 'projects.projects.transition_status',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Transition project lifecycle status (active, on_hold, completed, archived, legal_hold)',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/projects/{projectId}/status')]
#[ExposeWire(path: '/internal/v1/projects/projects/transition-status', allowedCallers: ['crm', 'ai'], mutation: true)]
#[RequiresPermission('projects.project.edit', resourceParam: 'projectId', entityType: 'projects.project')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class TransitionProjectStatusAction
{
    public function __construct(
        private ProjectRepository $projects,
    ) {}

    #[\NoDiscard]
    public function execute(TransitionProjectStatusInput $in, OperationContext $ctx): TransitionProjectStatusOutput
    {
        throw new DomainProblem(ProblemCategory::Conflict, 'projects.canonical_command_required',
            'Submit this command through /api/v1/tasks/projects.');
    }
}
