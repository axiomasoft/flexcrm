<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Tasks\Application\Actions\ProjectProjectionAction;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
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

#[Operation(
    id: 'projects.projects.create_from_template',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Create a project collaboration workspace from template with asynchronous space provisioning',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/projects/from-template', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/projects/projects/create-from-template', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'projects_create_from_template',
    description: 'Create a project workspace from template with asynchronous space provisioning and O(1) Principal-Group URNs.',
)]
#[RequiresPermission('projects.project.create')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class CreateProjectFromTemplateAction
{
    public function __construct(
        private ProjectRepository $projects,
        private ?AccessPipeline $access = null,
        private ?ProjectProjectionAction $projection = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateProjectFromTemplateInput $in, OperationContext $ctx): CreateProjectFromTemplateOutput
    {
        if (getenv('FLEXCRM_PROJECT_CREATION') === 'off') {
            throw new DomainProblem(ProblemCategory::Unavailable, 'projects.creation_disabled', 'Project creation is disabled.');
        }

        throw new DomainProblem(ProblemCategory::Conflict, 'projects.canonical_command_required',
            'Submit this command through /api/v1/tasks/projects.');
    }
}
