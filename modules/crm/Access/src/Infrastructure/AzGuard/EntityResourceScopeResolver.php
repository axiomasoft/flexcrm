<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Scopes\ProvidesAccessScope;
use AzGuard\Contracts\Scopes\ResourceScopeResolver;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\TenantRef;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Entity\EntityRef;

/**
 * Live `AzGuard\Contracts\Scopes\ResourceScopeResolver` converting `EntityRef` or domain entities
 * (`account_id`, `company_id`, `org_path`/`dept_path`, `project_id`, `board_id`/`pipeline_id`)
 * into canonical `AccessScope` (`TenantRef` + `AssignmentScopeRef`) (`S05 §2.1`, `S11`).
 */
final readonly class EntityResourceScopeResolver implements ResourceScopeResolver
{
    public function resolve(object $resource, ?AccessScope $selected = null): AccessScope
    {
        if ($resource instanceof ProvidesAccessScope) {
            return $resource->azguardScope();
        }

        if ($resource instanceof EntityRef) {
            $tenant = $selected?->tenant;
            if ($tenant === null || $tenant->isGlobal()) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.resource_tenant_unresolved',
                    detail: 'EntityRef scope resolution requires an explicit account tenant context.',
                );
            }

            return AccessScope::in(
                $tenant,
                AssignmentScopeRef::of($resource->type->value, $resource->id->value),
            );
        }

        $accountId = $this->readStringField($resource, ['account_id', 'accountId']);
        $tenant = $accountId !== null
            ? TenantRef::of('account', $accountId)
            : $selected?->tenant;

        if ($tenant === null || $tenant->isGlobal()) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.resource_tenant_unresolved',
                detail: 'Resource scope resolution failed closed because account_id is missing.',
            );
        }

        $entityType = $this->readStringField($resource, ['entity_type', 'entityType', 'resource_type', 'resourceType']);
        $entityId = $this->readStringField($resource, ['entity_id', 'entityId', 'resource_id', 'resourceId', 'id']);
        if ($entityType !== null && $entityId !== null && str_contains($entityType, '.')) {
            return AccessScope::in($tenant, AssignmentScopeRef::of($entityType, $this->boundedId($entityId)));
        }

        $boardId = $this->readStringField($resource, ['board_id', 'boardId', 'pipeline_id', 'pipelineId']);
        if ($boardId !== null) {
            return AccessScope::in($tenant, AssignmentScopeRef::of('pipeline', $this->boundedId($boardId)));
        }

        $projectId = $this->readStringField($resource, ['project_id', 'projectId']);
        if ($projectId !== null) {
            return AccessScope::in($tenant, AssignmentScopeRef::of('project', $this->boundedId($projectId)));
        }

        $orgPath = $this->readStringField($resource, ['org_path', 'orgPath', 'dept_path', 'deptPath']);
        if ($orgPath !== null) {
            return AccessScope::in($tenant, AssignmentScopeRef::of('department_subtree', $this->boundedId($orgPath)));
        }

        $companyId = $this->readStringField($resource, ['company_id', 'companyId']);
        if ($companyId !== null) {
            return AccessScope::in($tenant, AssignmentScopeRef::of('company', $this->boundedId($companyId)));
        }

        return AccessScope::in($tenant, $selected?->context);
    }

    /**
     * @param list<string> $candidates
     */
    private function readStringField(object $resource, array $candidates): ?string
    {
        foreach ($candidates as $field) {
            if (isset($resource->{$field}) && is_string($resource->{$field}) && $resource->{$field} !== '') {
                return $resource->{$field};
            }
            if (method_exists($resource, 'getAttribute')) {
                $val = $resource->getAttribute($field);
                if (is_string($val) && $val !== '') {
                    return $val;
                }
            }
        }

        return null;
    }

    private function boundedId(string $value): string
    {
        return strlen($value) <= 64 ? $value : hash('sha256', $value);
    }
}
