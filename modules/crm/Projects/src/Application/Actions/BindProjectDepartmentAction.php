<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Services\AclEpochDeltaPublisher;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectDepartmentBindingRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectDepartmentBinding;
use FlexCrm\Modules\Projects\Domain\ValueObjects\ProjectPrincipalUrn;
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
    id: 'projects.departments.bind',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Bind or unbind an organization ltree department on a project and sync Principal-Group URN epoch',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/projects/{projectId}/departments')]
#[ExposeWire(path: '/internal/v1/projects/departments/bind', allowedCallers: ['crm', 'ai'], mutation: true)]
#[RequiresPermission('projects.member.manage', resourceParam: 'projectId', entityType: 'projects.project')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'projects.core.enabled')]
final readonly class BindProjectDepartmentAction
{
    public function __construct(
        private ProjectRepository $projects,
        private ProjectDepartmentBindingRepository $departmentBindings,
        private AclEpochDeltaPublisher $deltaPublisher,
    ) {}

    #[\NoDiscard]
    public function execute(BindProjectDepartmentInput $in, OperationContext $ctx): BindProjectDepartmentOutput
    {
        $projectId = strtolower(trim($in->projectId));
        $mutation = strtolower(trim($in->mutation));
        if (! in_array($mutation, ['bind', 'upsert', 'unbind', 'remove'], true)) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_department_mutation',
                'Department mutation must be one of: bind, upsert, unbind, remove.',
            );
        }

        $project = $this->projects->findById($projectId);
        if ($project === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'projects.project_not_found', 'Project not found.');
        }
        $project->assertMutable();

        $deptUrn = ProjectPrincipalUrn::forDepartment($in->deptPath);
        $normalizedRole = ProjectPrincipalUrn::normalizeToDatabaseRole($in->defaultProjectRole);
        $previousEpoch = $project->aclEpoch;
        $isRemove = in_array($mutation, ['unbind', 'remove'], true);

        if ($isRemove) {
            $resolvedDeptPath = $deptUrn->deptPath ?? trim($in->deptPath);
            $inTxMutation = function () use ($project, $resolvedDeptPath): void {
                $this->departmentBindings->removeBinding($project->id, $resolvedDeptPath);
            };
        } else {
            $binding = new ProjectDepartmentBinding(
                id: UuidV7::generate(),
                projectId: $project->id,
                companyId: $project->companyId,
                deptPath: $deptUrn->deptPath ?? trim($in->deptPath),
                includeSubdepartments: $in->includeSubdepartments,
                defaultProjectRole: $normalizedRole,
            );
            $inTxMutation = function () use ($binding): void {
                $this->departmentBindings->upsertBinding($binding);
            };
        }

        $idempotencyKey = $ctx->idempotencyKey ?? ('bind-dept:'.$ctx->operationId->value);
        $updatedProject = $this->projects->bumpAclEpochWithOutbox(
            projectId: $project->id,
            accountId: $ctx->accountId->value,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyKey,
            eventType: 'core.entity.acl_changed.v1',
            payloadBuilder: static fn (int $newAclEpoch): array => [
                'events' => ['core.entity.acl_changed.v1', 'projects.members.changed.v1'],
                'project_id' => $project->id,
                'previous_acl_version' => $previousEpoch,
                'new_acl_version' => $newAclEpoch,
                'principal_urn' => $deptUrn->value,
                'dept_path' => $deptUrn->deptPath,
                'include_subdepartments' => $in->includeSubdepartments,
                'default_project_role' => $normalizedRole,
                'mutation' => $isRemove ? 'unbind' : 'bind',
                'share_rules_changed' => true,
            ],
            traceparent: $ctx->traceparent,
            inTxMutation: $inTxMutation,
        );

        $this->deltaPublisher->publishDelta([
            'account_id' => $ctx->accountId->value,
            'company_id' => $updatedProject->companyId,
            'project_id' => $updatedProject->id,
            'acl_epoch' => $updatedProject->aclEpoch,
            'previous_acl_epoch' => $previousEpoch,
            'principal_urn' => $deptUrn->value,
            'mutation' => $isRemove ? 'unbind' : 'bind',
            'dept_path' => $deptUrn->deptPath,
            'include_subdepartments' => $in->includeSubdepartments,
        ]);

        return new BindProjectDepartmentOutput(
            projectId: $updatedProject->id,
            deptPath: $deptUrn->deptPath ?? trim($in->deptPath),
            mutation: $isRemove ? 'unbind' : 'bind',
            departmentUrn: $deptUrn->value,
            aclEpoch: $updatedProject->aclEpoch,
        );
    }
}
