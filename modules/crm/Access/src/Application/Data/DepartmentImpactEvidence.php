<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Data;

use FlexCrm\Modules\Access\Application\Services\ResourceGrantMatcher;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgScopeResourceMatcher;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\PreResolvedOrgScopeCompiler;

/** A single verified role, never the union of an employee's permissions. */
final readonly class DepartmentImpactEvidence
{
    public array $plans;

    public function __construct(
        public AccessEvaluationContext $context,
        private CompiledPermissionCatalog $catalog,
        private array $grants,
        private ?string $pin,
        private array $memberships,
        private array $paths,
        private array $groups,
        public array $versions,
    ) {
        $this->plans = PreResolvedOrgScopeCompiler::forMemberships(
            $context->toClaims(), $pin, $grants, $memberships, $paths,
        );
    }

    public function allows(string $permission, array $facts, array $acl): bool
    {
        $key = $this->catalog->storedGrantKey($permission, $this->grants, $this->plans);
        if ($key === null || $this->grants[$key]['effect'] !== 'allow' || ($facts['company_id'] ?? null) !== $this->context->companyId) {
            return false;
        }
        $snapshot = ['departments' => $this->plans, 'visible_companies' => [$this->context->companyId],
            'subtree_companies' => [$this->context->companyId]];
        if (in_array($facts['group_id'] ?? null, $this->groups, true)) {
            $facts['group_member_ids'] = [$this->context->actorId];
        }

        $read = in_array($permission, ['org.department.view', 'org.member.view', 'projects.project.view', 'tsk.task.view'], true);

        return OrgScopeResourceMatcher::allows($this->context->toClaims(), $snapshot, $this->grants[$key], $key, (object) $facts)
            && ResourceGrantMatcher::allowsAcl($acl, $this->context, array_column($this->memberships, 'department_id'), $this->groups, $read);
    }

    public function fields(string $permission, array $schema): ResolvedFieldPolicy
    {
        $key = $this->catalog->storedGrantKey($permission, $this->grants, $this->plans);

        $policy = $key !== null && $this->grants[$key]['effect'] === 'allow' ? $this->grants[$key]['field_policy'] : [];

        return ResolvedFieldPolicy::resolve($schema, $policy);
    }

    /** @return array<string,string> path keyed by the actual membership or the assignment pin */
    public function projectPaths(): array
    {
        $key = $this->catalog->storedGrantKey('projects.project.view', $this->grants, $this->plans);
        if ($key === null || $this->grants[$key]['effect'] !== 'allow') {
            return [];
        }
        $roots = $this->plans[$key]['roots'] ?? ($this->pin === null
            ? array_column($this->memberships, 'department_id') : [$this->pin]);

        return array_intersect_key($this->paths, array_flip($roots));
    }
}
