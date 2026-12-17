<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Queries;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Application\Data\DepartmentImpactEvidence;
use FlexCrm\Modules\Access\Application\Ports\AccessAuthorityQuery;
use FlexCrm\Modules\Access\Application\Ports\RoleRepository;
use FlexCrm\Modules\Access\Application\Services\PolicySnapshotVerifier;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AdmittedClaimsExtractor;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgDepartmentImpactEvidenceRepository;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgDepartmentScopePlanRepository;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentImpactChange;

final class DepartmentImpactQuery
{
    private ?AccessProof $preparedFor = null;
    private ?object $snapshot = null;
    private ?object $policy = null;

    public function __construct(
        private readonly ScopedDatabasePort $database,
        private readonly AdmittedClaimsExtractor $claims,
        private readonly AccessAuthorityQuery $authority,
        private readonly RoleRepository $roles,
        private readonly CompiledPermissionCatalog $catalog,
        private readonly PgDepartmentImpactEvidenceRepository $repository,
        private readonly PolicySnapshotVerifier $verifier,
    ) {}

    /** Fetch under the admitted binding, then verify the signature at transaction level zero. */
    public function prepare(AccessProof $operator): void
    {
        $claims = $this->claims->extract(FlexCrmAccessContext::class.'.delegation');
        if ($operator !== $claims['proof'] || $this->database->isActive()) {
            throw FlexCrmAccessContext::inactive();
        }
        if ($this->preparedFor === $operator) {
            return;
        }

        $this->preparedFor = null;
        [$context, $snapshot] = $this->database->run(function () use ($operator, $claims): array {
            $context = new AccessEvaluationContext(
                $operator->accountId(), $this->database->scope()->incarnation, $operator->companyId(), ScopeMode::Scoped,
                $operator->actorId(), $operator->roleId(), $claims['active_role_slug'], $operator->roleRevision(),
                $operator->policyEpoch(), $operator->accessEpoch(), $operator->orgEpoch(),
            );
            $db = $this->authority->assertBoundConnection($context, 2000);

            return [$context, $this->roles->fetchCurrentEntitlementPolicy($db, $context->accountId, $context->policyEpoch, false)];
        });
        $this->policy = $this->verifier->verifyForRead($context, $snapshot);
        $this->snapshot = $snapshot;
        $this->preparedFor = $operator;
    }

    /** Recheck the exact signed bytes on the writer and keep the policy locked through commit. */
    public function assertCurrentPolicy(AccessProof $operator): void
    {
        $policy = $this->policy;
        if ($this->preparedFor !== $operator || $policy === null || !$this->database->isActive()) {
            throw PolicySnapshotVerifier::unavailable();
        }
        $row = $this->roles->fetchCurrentEntitlementPolicy($this->database->connection(),
            $operator->accountId(), $operator->policyEpoch(), true);
        if ((array) $row !== (array) $this->snapshot) {
            throw PolicySnapshotVerifier::unavailable();
        }
        $slot = $policy->slots->{'base:plan'} ?? null;
        if ($policy->policy_epoch !== $operator->policyEpoch() || strtotime($policy->issued_at) > time()
            || strtotime($policy->expires_at) <= time() || ($slot->state ?? null) !== 'active'
            || (isset($slot->effective_from) && strtotime($slot->effective_from) > time())
            || (isset($slot->effective_until) && strtotime($slot->effective_until) <= time())
            || !in_array($policy->account_billing_state, ['active', 'trial'], true)) {
            throw PolicySnapshotVerifier::unavailable();
        }
    }

    /** @return array{operator:DepartmentImpactEvidence, users:array, features:object, version:string} */
    public function resolve(AccessProof $operator, ?DepartmentImpactChange $change = null): array
    {
        $admitted = $this->claims->extract(FlexCrmAccessContext::class.'.delegation');
        $scope = $this->database->scope();
        $db = $this->database->connection();
        if ($operator !== $admitted['proof'] || $operator->principalType() !== 'spa' || $admitted['agent_id'] !== null
            || $scope->scopeMode !== ScopeMode::Scoped || $scope->binding === null
            || $scope->actorId !== $operator->actorId() || $scope->accountId !== $operator->accountId()
            || $scope->scopeId !== $operator->companyId() || $scope->activeRoleId !== $operator->roleId()
            || !$this->database->isActive() || !$db->getRawPdo()?->inTransaction()) {
            throw FlexCrmAccessContext::inactive();
        }
        $account = $operator->accountId();
        $company = $operator->companyId();
        $this->assertCurrentPolicy($operator);
        $policy = $this->policy ?? throw PolicySnapshotVerifier::unavailable();
        $users = array_values(array_unique([$operator->actorId(), ...($change?->userIds ?? [])]));
        [$departments, $memberships] = PgDepartmentScopePlanRepository::state($db, $company, $users);
        $paths = array_column($departments, 'path', 'id');
        $afterPaths = $paths;
        $afterMemberships = $memberships;
        if ($change !== null) {
            $before = array_column($change->beforeDepartments, null, 'id');
            $after = array_column($change->afterDepartments, 'path', 'id');
            $removed = array_diff_key($before, $after);
            $affected = array_filter($memberships, static fn (array $m): bool => in_array($m['user_id'], $change->userIds, true));
            if ($company !== $change->companyId || $change->orgEpoch !== $operator->orgEpoch()
                || count($removed) !== ($change->change === 'close' ? 1 : 0)
                || count($before) !== count($change->beforeDepartments) || count($after) !== count($change->afterDepartments)
                || $before === [] || $before != array_intersect_key($departments, $before)
                || array_diff_key($after, $before) !== [] || count(array_unique($change->userIds)) !== count($change->userIds)
                || self::membershipMap($change->beforeMemberships) !== self::membershipMap($affected)
                || array_diff(array_column($affected, 'department_id'), array_keys($before)) !== []
                || array_diff(array_column($change->afterMemberships, 'department_id'), array_keys($after)) !== []
                || array_diff(array_column($change->afterMemberships, 'user_id'), $change->userIds) !== []) {
                throw FlexCrmAccessContext::inactive();
            }
            $afterPaths = $after + array_diff_key($paths, $before);
            $afterMemberships = $change->afterMemberships;
            if (count(array_unique($afterPaths)) !== count($afterPaths)
                || count(self::membershipMap($afterMemberships)) !== count($afterMemberships)) {
                throw FlexCrmAccessContext::inactive();
            }
        }

        $sessions = $this->repository->sessions($db, $company, $users);
        $grants = $this->repository->grants($db, $company, array_unique(array_column($sessions, 'active_role_id')));
        $groups = $this->repository->groups($db, $company, $users);
        $current = null;
        $pairs = [];
        foreach ($sessions as $row) {
            $actor = $row->principal_id;
            $isOperator = $row->channel === $admitted['channel'] && $actor === $operator->actorId() && hash_equals($operator->sessionKey(), $row->session_key);
            $affected = in_array($actor, $change?->userIds ?? [], true);
            if (!$isOperator && !$affected) {
                continue;
            }
            if (!in_array($row->channel, ['web_session', 'oauth_token', 'mcp_session', 'queue_job'], true)) {
                throw FlexCrmAccessContext::inactive();
            }
            $context = new AccessEvaluationContext(
                $account, $scope->incarnation, $company, ScopeMode::Scoped, $actor, $row->active_role_id,
                $row->code, (int) $row->role_revision, $policy->policy_epoch, (int) $row->access_epoch, $operator->orgEpoch(),
            );
            $state = $this->authority->fetchActiveRoleState($db, $context, [
                'user', $actor, $row->session_key, (int) $row->session_epoch, $row->channel,
            ]);
            if ($state === null || $state->department_id !== $row->department_id
                || !in_array($state->seat_state, ['active', 'frozen_over_quota'], true)
                || ($isOperator && (($change !== null && $state->seat_state !== 'active') || $context->activeRoleId !== $operator->roleId()
                    || $context->roleRevision !== $operator->roleRevision() || $context->accessEpoch !== $operator->accessEpoch()
                    || (int) $row->session_epoch !== $operator->sessionEpoch() || $context->activeRoleSlug !== $scope->activeRoleSlug))) {
                throw FlexCrmAccessContext::inactive();
            }
            $matrix = $grants[$context->activeRoleId] ?? [];
            $build = fn (array $paths, array $members, array $permissions): DepartmentImpactEvidence => new DepartmentImpactEvidence(
                $context, $this->catalog, $permissions, $row->department_id,
                array_values(array_filter($members, static fn (array $m): bool => $m['user_id'] === $actor)),
                $paths, $groups[$actor] ?? [], [
                    $row->assignment_id, $row->active_role_id, $row->role_revision, $row->id, $row->session_epoch,
                    $row->access_epoch, $row->org_scope_epoch, $row->department_id, $state->seat_state,
                    $groups[$actor] ?? [], array_values(array_column(array_filter($memberships,
                        static fn (array $member): bool => $member['user_id'] === $actor), 'id')),
                ],
            );
            if ($isOperator) {
                $current = $build($paths, $memberships, array_intersect_key($matrix, array_flip($operator->effectivePermissions())));
            }
            if ($affected) {
                $pairs[$actor][] = [$build($paths, $memberships, $matrix), $build($afterPaths, $afterMemberships, $matrix)];
            }
        }
        if ($current === null || array_diff($change?->userIds ?? [], array_keys($pairs)) !== []) {
            throw FlexCrmAccessContext::inactive();
        }

        if ($change !== null) {
            $ids = $change->affectedDepartmentIds();
            // The new parent receives a child even when its own path and memberships stay unchanged.
            $pathsToIds = array_flip($afterPaths);
            $receivers = [];
            foreach ($ids as $id) {
                if (!isset($afterPaths[$id]) || $paths[$id] === $afterPaths[$id]) {
                    continue;
                }
                $separator = strrpos($afterPaths[$id], '.');
                if ($separator !== false) {
                    $parent = substr($afterPaths[$id], 0, $separator);
                    $receivers[] = $pathsToIds[$parent] ?? throw FlexCrmAccessContext::inactive();
                }
            }
            $ids = array_values(array_unique([...$ids, ...$receivers]));
            sort($ids, SORT_STRING);
            $ancestors = $this->authority->fetchDepartmentAncestors($db, $company, $ids);
            $acl = $this->acl('org_department', $ids);
            foreach ($ids as $id) {
                $facts = ['company_id' => $company, 'department_id' => $id,
                    'owner_id' => $departments[$id]['head_user_id'], 'department_ancestors' => $ancestors[$id] ?? []];
                $write = isset($removed[$id]) ? 'org.department.delete' : 'org.department.edit';
                if (!$operator->allows('org.department.view') || !$operator->allows($write)
                    || !$current->allows('org.department.view', $facts, $acl[$id] ?? [])
                    || !$current->allows($write, $facts, $acl[$id] ?? [])) {
                    throw FlexCrmAccessContext::inactive();
                }
            }
        }

        return ['operator' => $current, 'users' => $pairs, 'features' => clone $policy->features, 'version' => $policy->policy_digest];
    }

    public function acl(string $type, array $ids): array
    {
        $db = $this->database->connection();

        return $this->repository->acl($db, $this->database->scope()->scopeId, $type, $ids);
    }

    private static function membershipMap(array $members): array
    {
        $result = [];
        foreach ($members as $member) {
            $key = $member['user_id'].':'.$member['department_id'];
            if (isset($result[$key])) {
                throw FlexCrmAccessContext::inactive();
            }
            $result[$key] = [$member['role'], $member['is_primary']];
        }
        ksort($result, SORT_STRING);

        return $result;
    }
}
