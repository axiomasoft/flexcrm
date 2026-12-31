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
    id: 'projects.projects.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Update project metadata, visibility, features, and custom fields under OCC',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/projects/{projectId}')]
#[ExposeWire(path: '/internal/v1/projects/projects/update', allowedCallers: ['crm', 'ai'], mutation: true)]
#[RequiresPermission('projects.project.edit', resourceParam: 'projectId', entityType: 'projects.project')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class UpdateProjectAction
{
    public function __construct(
        private ProjectRepository $projects,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateProjectInput $in, OperationContext $ctx): UpdateProjectOutput
    {
        throw new DomainProblem(ProblemCategory::Conflict, 'projects.canonical_command_required',
            'Submit this command through /api/v1/tasks/projects.');
    }
}
