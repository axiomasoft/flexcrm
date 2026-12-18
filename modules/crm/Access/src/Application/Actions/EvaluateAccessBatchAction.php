<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Application\Ports\AccessAuthorityQuery;
use FlexCrm\Modules\Access\Application\Ports\ResourceAclRepository;
use FlexCrm\Modules\Access\Application\Services\PolicySnapshotVerifier;
use FlexCrm\Modules\Access\Application\Services\ResourceGrantMatcher;
use stdClass;

final readonly class EvaluateAccessBatchAction
{
    public function __construct(
        private ScopedDatabasePort $database,
        private AccessAuthorityQuery $authority,
        private ResourceAclRepository $resources,
        private PolicySnapshotVerifier $policies,
    ) {}

    /** @param ?array{string, string, string, int, string} $session */
    public function execute(
        AccessEvaluationContext $context,
        array $checks,
        ?int $expectedEpoch = null,
        ?array $session = null,
        ?array $permissions = null,
    ): array {
        if ($this->database->isActive()) {
            throw PolicySnapshotVerifier::unavailable();
        }
        $snapshot = $this->database->run(fn (): object =>
            $this->authority->fetchPolicySnapshot($this->authority->assertBoundConnection($context, 150), $context->accountId));
        $policy = $this->policies->verifyForRead($context, $snapshot);

        return $this->database->run(function () use ($context, $checks, $expectedEpoch, $session, $permissions, $policy, $snapshot): array {
            $db = $this->authority->assertBoundConnection($context, 150);
            if ($snapshot != $this->authority->fetchPolicySnapshot($db, $context->accountId)) {
                throw PolicySnapshotVerifier::unavailable();
            }
            $result = $this->evaluateInTransaction($db, $policy->features, $context, $checks, $expectedEpoch, $session, $permissions);
            if ($snapshot != $this->authority->fetchPolicySnapshot($db, $context->accountId)
                || ($context->hasDeadline() && $context->remainingMs() === 0)) {
                throw PolicySnapshotVerifier::unavailable();
            }

            return $result;
        });
    }

    private function evaluateInTransaction(
        object $db,
        stdClass $features,
        AccessEvaluationContext $context,
        array $checks,
        ?int $expectedEpoch,
        ?array $session,
        ?array $permissions,
    ): array {
        $state = $this->authority->fetchActiveRoleState($db, $context, $session);
        if ($expectedEpoch !== null && $expectedEpoch !== $context->accessEpoch) {
            $state = null;
        }
        $matrix = $state === null ? [] : $this->authority->fetchRoleMatrix($db, $context->activeRoleId);
        $requested = [];
        $results = [];
        $allowedPermissions = $permissions === null ? null : array_fill_keys($permissions, true);
        foreach ($checks as $ref => $check) {
            if ($session === null && $allowedPermissions === null
                && $check['resource_type'] === 'tsk_task' && !array_key_exists('field', $check)
                && in_array($check['capability'], ['tsk.task.view', 'tasks.task.view'], true)) {
                $grant = self::wireTaskViewGrant($matrix);
                $check['capability'] = 'tsk.task.view';
            } else {
                $grant = $allowedPermissions === null || isset($allowedPermissions[$check['capability']])
                    ? ($matrix[$check['capability']] ?? null)
                    : null;
            }
            $reason = ResourceGrantMatcher::denyReason($features, $state !== null, $check, $grant);
            if ($reason === null && $state->seat_state === 'frozen_over_quota' && !ResourceGrantMatcher::isReadAction($grant['action'])) {
                $reason = 'rbac_denied';
            }
            $results[$ref] = [
                'allowed' => false, 'deny_reason' => $reason, 'effective_scope' => 'none',
                'fls_policy_hash' => $this->authority->canonicalPolicyHash($grant['field_policy'] ?? []),
            ];
            if ($reason === null) {
                $requested[$check['resource_type']][$ref] = $check + ['grant' => $grant];
            }
        }
        foreach ($requested as $type => $items) {
            $this->resolveResources($db, $context, $state->department_id, $type, $items, $results);
        }
        if ($requested !== [] && $this->authority->fetchActiveRoleState($db, $context, $session) != $state) {
            throw PolicySnapshotVerifier::unavailable();
        }

        return [
            'results' => $results, 'access_epoch' => $context->accessEpoch,
            'role_revision' => $context->roleRevision, 'policy_epoch' => $context->policyEpoch,
            'evaluated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    private static function wireTaskViewGrant(array $matrix): ?array
    {
        $selected = null;
        foreach (['tsk.task.view', 'tasks.task.view'] as $permission) {
            if (!array_key_exists($permission, $matrix)) {
                continue;
            }

            $grant = $matrix[$permission];
            if (!is_array($grant) || ($grant['permission_key'] ?? null) !== $permission
                || ($grant['effect'] ?? null) !== 'allow'
                || !in_array($grant['module_key'] ?? null, ['tsk', 'tasks'], true)
                || ($grant['entity_key'] ?? null) !== 'task' || ($grant['action'] ?? null) !== 'view'
                || !is_string($grant['data_scope'] ?? null)
                || !is_array($grant['stage_scope'] ?? null) || !is_array($grant['condition'] ?? null)
                || !is_array($grant['field_policy'] ?? null)) {
                return null;
            }

            // The resource matcher uses the tsk namespace for task-specific constraints.
            $grant['permission_key'] = 'tsk.task.view';
            $grant['module_key'] = 'tsk';
            if ($selected !== null && $selected !== $grant) {
                return null;
            }
            $selected = $grant;
        }

        return $selected;
    }

    private function resolveResources(object $db, AccessEvaluationContext $context, ?string $pin, string $type, array $items, array &$results): void
    {
        $ids = array_values(array_unique(array_column($items, 'resource_id')));
        $scope = $this->database->scope();
        $resources = $this->resources->fetchResources($db, $type, $ids, $scope->actorId);
        if ($resources === null || $resources === []) {
            foreach (array_keys($items) as $ref) {
                $results[$ref]['deny_reason'] = 'rls_denied';
            }
            return;
        }
        $acl = $this->resources->fetchAclRows($db, $type, $ids);
        $actorDepartments = $this->resources->fetchActorDepartmentsByCompany($db, $context->actorId);
        $groupIds = ResourceGrantMatcher::collectGroupIds($acl, $resources);
        $groups = $groupIds === [] ? [] : $this->resources->fetchActorGroupsByCompany($db, $context->actorId, $groupIds);
        $grants = array_column($items, 'grant', 'capability');
        $departments = $this->authority->resolveDepartmentPlans($db, $context, $pin, $grants);
        $subtree = $scope->scopeMode === ScopeMode::HoldingAll
            && in_array('holding_subtree', array_column($grants, 'data_scope'), true)
            ? $this->authority->resolveHoldingSubtreeCompanies($db, $context->actorId, $context->companyId)
            : $scope->visibleScopeIds;
        $resourceDepartments = $departments === [] ? [] : $this->resources->fetchResourceDepartments($db, $type, $resources, $ids);
        $ancestors = $departments === [] || $resourceDepartments === []
            ? []
            : $this->authority->fetchDepartmentAncestors($db, $context->companyId, array_values(array_unique(array_merge(...array_values($resourceDepartments)))));

        ResourceGrantMatcher::applyResourceDecisions(
            $context, $scope->scopeMode, $scope->visibleScopeIds, $type, $items,
            $resources, $acl, $actorDepartments, $groups, $departments, $subtree, $resourceDepartments, $ancestors, $results,
        );
    }
}
