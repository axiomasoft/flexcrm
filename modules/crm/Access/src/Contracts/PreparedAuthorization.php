<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Contracts;

use FlexChassis\Kernel\Scope\ScopeContext;

final readonly class PreparedAuthorization
{
    public function __construct(
        public object $connection,
        public string $accountId,
        public string $companyId,
        public string $actorId,
        public string $principalType,
        public string $principalId,
        public string $activeRoleId,
        public string $activeRoleSlug,
        public string $sessionId,
        public string $assignmentId,
        public int $sessionEpoch,
        public int $roleRevision,
        public int $policyEpoch,
        public int $accessEpoch,
        public int $orgScopeEpoch,
        public int $hierarchyEpoch,
        public string $permission,
        public ResolvedFieldPolicy $fields,
        public bool $staleEntitlements = false,
        public string $dataScope = 'none',
        public array $departmentPlan = [],
        public array $condition = [],
        public array $stageScope = [],
        public array $companyScopeIds = [],
        public bool $mutation = false,
    ) {}

    /** Permissions used together must refer to the very same admission, including its fences. */
    public function sameAuthority(self $other): bool
    {
        return $this->connection === $other->connection
            && $this->accountId === $other->accountId && $this->companyId === $other->companyId
            && $this->actorId === $other->actorId && $this->activeRoleId === $other->activeRoleId
            && $this->principalType === $other->principalType && $this->principalId === $other->principalId
            && $this->activeRoleSlug === $other->activeRoleSlug && $this->sessionId === $other->sessionId
            && $this->assignmentId === $other->assignmentId && $this->sessionEpoch === $other->sessionEpoch
            && $this->roleRevision === $other->roleRevision && $this->accessEpoch === $other->accessEpoch
            && $this->policyEpoch === $other->policyEpoch && $this->orgScopeEpoch === $other->orgScopeEpoch
            && $this->hierarchyEpoch === $other->hierarchyEpoch;
    }

    /** @return list<string> */
    public function visibleCompaniesFor(ScopeContext $scope): array
    {
        if ($scope->scopeMode->isSystem() || $scope->binding === null
            || $scope->accountId !== $this->accountId || $scope->scopeId !== $this->companyId
            || $scope->actorId !== $this->actorId || $scope->activeRoleId !== $this->activeRoleId
            || $scope->activeRoleSlug !== $this->activeRoleSlug) {
            return [];
        }

        return array_values(array_intersect($this->companyScopeIds, $scope->visibleScopeIds));
    }

    /** For operations on the active company that cannot evaluate individual rows. */
    public function allowsWholeCompany(): bool
    {
        return in_array($this->dataScope, ['company', 'holding_all', 'holding_subtree'], true)
            && $this->hasUnconditionalScope();
    }

    /** Row-aware callers must still enforce ownership, departments or other data scopes. */
    public function hasUnconditionalScope(): bool
    {
        return $this->condition === [] && $this->stageScope === []
            && in_array($this->companyId, $this->companyScopeIds, true);
    }
}
