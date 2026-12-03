<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectEntityLinkRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectEntityLink;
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
    id: 'projects.projects.link_entity',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Link or unlink a business entity on a project workspace with guest summary exposure control',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/projects/{projectId}/links')]
#[ExposeWire(path: '/internal/v1/projects/projects/link-entity', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'projects_link_entity',
    description: 'Link or unlink an entity (deal, task, smart process record) on a project workspace with guest summary visibility control.',
)]
#[RequiresPermission('projects.project.edit', resourceParam: 'projectId', entityType: 'projects.project')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class LinkEntityToProjectAction
{
    public function __construct(
        private ProjectRepository $projects,
        private ProjectEntityLinkRepository $links,
    ) {}

    #[\NoDiscard]
    public function execute(LinkEntityToProjectInput $in, OperationContext $ctx): LinkEntityToProjectOutput
    {
        $projectId = strtolower(trim($in->projectId));
        $entityType = strtolower(trim($in->entityType));
        $entityId = strtolower(trim($in->entityId));
        $mutation = strtolower(trim($in->mutation));

        if (! in_array($mutation, ['link', 'unlink'], true)) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_link_mutation',
                'Entity link mutation must be either "link" or "unlink".',
            );
        }

        $project = $this->projects->findById($projectId);
        if ($project === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'projects.project_not_found', 'Project not found.');
        }
        $project->assertMutable();

        if ($mutation === 'unlink') {
            $this->links->removeLink($project->id, $entityType, $entityId);

            return new LinkEntityToProjectOutput(
                projectId: $project->id,
                entityType: $entityType,
                entityId: $entityId,
                exposeSummaryToGuests: false,
                linked: false,
            );
        }

        $saved = $this->links->upsertLink(new ProjectEntityLink(
            id: UuidV7::generate(),
            projectId: $project->id,
            companyId: $project->companyId,
            entityType: $entityType,
            entityId: $entityId,
            exposeSummaryToGuests: $in->exposeSummaryToGuests,
        ));

        return new LinkEntityToProjectOutput(
            projectId: $saved->projectId,
            entityType: $saved->entityType,
            entityId: $saved->entityId,
            exposeSummaryToGuests: $saved->exposeSummaryToGuests,
            linked: true,
        );
    }
}
