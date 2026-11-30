<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Domain\FieldPolicyMode;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\PreResolvedOrgScopeCompiler;
use FlexCrm\Modules\OrgStructure\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use stdClass;

final readonly class AccessBatchEvaluator
{
    private const array RESOURCE_CAPABILITIES = [
        'org_company' => 'org.company.',
        'org_department' => 'org.department.',
        'org_user' => 'org.member.',
        'crm_deal' => 'crm.deal.',
        'tsk_task' => 'tsk.task.',
        'vertical_object' => 'cns.object.',
    ];

    private const array ACL_ROLES = ['read' => 'reader', 'write' => 'writer', 'owner' => 'owner'];

    public function __construct(
        private ScopedDatabasePort $database,
        private RoleAdministrationService $roles,
        private Ed25519SnapshotVerifier $verifier,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    public function evaluate(
        WireContext $claims, string $principalType, string $principalId,
        string $sessionKey, int $sessionEpoch, string $channel, array $permissions, array $checks,
        ?int $expectedEpoch = null, ?WireDeadlineBudget $deadline = null,
    ): array {
        return $this->decide($claims, $checks, $expectedEpoch, $deadline,
            [$principalType, $principalId, $sessionKey, $sessionEpoch, $channel], $permissions);
    }

    public function evaluateWire(WireContext $claims, array $checks, ?int $expectedEpoch, WireDeadlineBudget $deadline): array
    {
        return $this->decide($claims, $checks, $expectedEpoch, $deadline);
    }

    private function decide(WireContext $claims, array $checks, ?int $expectedEpoch, ?WireDeadlineBudget $deadline,
        ?array $session = null, ?array $permissions = null,
    ): array {
        return $this->readAuthority($claims, $deadline, 150, function (Connection $db, stdClass $features) use (
            $claims, $session, $permissions, $checks, $expectedEpoch,
        ): array {
            $state = $this->activeRole($db, $claims, $session);
            if ($expectedEpoch !== null && $expectedEpoch !== $claims->accessEpoch) {
                $state = null;
            }
            $matrix = $state === null ? [] : $this->roles->matrix($db, $claims->activeRoleId);
            $requested = [];
            $results = [];
            $permissions = $permissions === null ? null : array_fill_keys($permissions, true);
            foreach ($checks as $ref => $check) {
                $grant = $permissions === null || isset($permissions[$check['capability']])
                    ? ($matrix[$check['capability']] ?? null) : null;
                $reason = self::denyReason($features, $state !== null, $check, $grant);
                if ($reason === null && $state->seat_state === 'frozen_over_quota' && !self::isRead($grant['action'])) {
                    $reason = 'rbac_denied';
                }
                $results[$ref] = [
                    'allowed' => false, 'deny_reason' => $reason, 'effective_scope' => 'none',
                    'fls_policy_hash' => $this->policyHash($grant['field_policy'] ?? []),
                ];
                if ($reason === null) {
                    $requested[$check['resource_type']][$ref] = $check + ['grant' => $grant];
                }
            }
            foreach ($requested as $type => $items) {
                $this->resolveResources($db, $claims, $state->department_id, $type, $items, $results);
            }
            if ($requested !== [] && $this->activeRole($db, $claims, $session) != $state) {
                throw self::unavailable();
            }

            return ['results' => $results, 'access_epoch' => $claims->accessEpoch, 'role_revision' => $claims->roleRevision,
                'policy_epoch' => $claims->policyEpoch, 'evaluated_at' => gmdate('Y-m-d\TH:i:s\Z')];
        });
    }

    public function entitySnapshot(WireContext $claims, string $type, string $id, WireDeadlineBudget $deadline): array
    {
        return $this->readAuthority($claims, $deadline, 250, function (Connection $db) use ($claims, $type, $id): array {
            // Take the entity lock before any row lock can allocate this transaction's revision.
            if (!$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                ['access:entity-acl:'.$claims->companyId.':'.$type.':'.$id], false)) {
                throw self::unavailable();
            }
            if ($this->activeRole($db, $claims) === null) {
                throw new WireError('active_role_mismatch', 403, 'The signed active role is unavailable.');
            }
            $epoch = (int) $db->scalar('SELECT pg_catalog.pg_current_xact_id()::text', [], false);
            if ($epoch < 1 || $epoch > 9_007_199_254_740_991) {
                throw self::unavailable();
            }
            $resource = $this->resources($db, $type, [$id]);
            $acl = $resource !== null && !$resource->where('entity.company_id', $claims->companyId)->exists() ? collect()
                : $this->aclRows($db, $type, [$id])->where('company_id', $claims->companyId)
                    ->whereRaw('(expires_at IS NULL OR expires_at > pg_catalog.statement_timestamp())')
                    ->orderBy('subject_type')->orderBy('subject_id')->get(['subject_type', 'subject_id', 'access_level']);

            if ($this->activeRole($db, $claims) === null) {
                throw self::unavailable();
            }

            return ['entity_acl_epoch' => $epoch, 'entries' => $acl->map(static fn (object $row): array => [
                'subject_type' => $row->subject_type,
                'subject_id' => $row->subject_id,
                'role_key' => self::ACL_ROLES[$row->access_level] ?? throw self::unavailable(),
            ])->all()];
        });
    }

    private function readAuthority(WireContext $claims, ?WireDeadlineBudget $deadline, int $timeout, callable $read): array
    {
        if ($this->database->isActive()) {
            throw self::unavailable();
        }
        $snapshot = $this->database->run(fn (): object =>
            $this->policyRow($this->boundConnection($claims, $deadline, $timeout), $claims->accountId));
        try {
            $policy = $this->verifier->verify($claims->accountId, $snapshot->payload_jcs, $snapshot->ed25519_sig, $snapshot->key_id);
        } catch (WireError) {
            throw self::unavailable();
        }
        if ($policy->policy_epoch !== $claims->policyEpoch || strtotime($policy->issued_at) > time()
            || strtotime($policy->read_stale_until) <= time()) {
            throw self::unavailable();
        }

        return $this->database->run(function () use ($claims, $deadline, $timeout, $read, $policy, $snapshot): array {
            $db = $this->boundConnection($claims, $deadline, $timeout);
            if ($snapshot != $this->policyRow($db, $claims->accountId)) {
                throw self::unavailable();
            }
            $result = $read($db, $policy->features);
            if ($snapshot != $this->policyRow($db, $claims->accountId) || ($deadline !== null && $deadline->remainingMs() === 0)) {
                throw self::unavailable();
            }

            return $result;
        });
    }

    public static function denyReason(stdClass $features, bool $active, array $check, ?array $grant): ?string
    {
        $feature = AccessExplainService::featureFor($check['capability']);
        if ($feature !== null && ($features->{$feature} ?? false) !== true) {
            return 'tariff_feature_disabled';
        }
        if (!$active) {
            return 'active_role_mismatch';
        }
        if ($grant === null || $grant['effect'] !== 'allow' || $grant['data_scope'] === 'none') {
            return 'rbac_denied';
        }
        $field = $check['field'] ?? null;
        if ($field !== null) {
            $policy = ResolvedFieldPolicy::resolve(AccessExplainService::paths($field), $grant['field_policy']);
            $minimum = self::isRead($grant['action'] ?? substr(strrchr($check['capability'], '.'), 1))
                ? FieldPolicyMode::Masked : FieldPolicyMode::ReadWrite;
            if ($policy->mode($field)->rank() < $minimum->rank()) {
                return 'fls_denied';
            }
        }

        return null;
    }

    private function resolveResources(Connection $db, WireContext $claims, ?string $pin, string $type, array $items, array &$results): void
    {
        $ids = array_values(array_unique(array_column($items, 'resource_id')));
        $resources = $this->resources($db, $type, $ids)?->get()->groupBy('resource_id');
        if ($resources === null || $resources->isEmpty()) {
            foreach (array_keys($items) as $ref) {
                $results[$ref]['deny_reason'] = 'rls_denied';
            }
            return;
        }
        $acl = $this->aclRows($db, $type, $ids)->select('company_id', 'resource_id', 'subject_type', 'subject_id', 'access_level')
            ->selectRaw('(expires_at IS NULL OR expires_at > pg_catalog.statement_timestamp()) AS active')->get()
            ->groupBy(static fn (object $entry): string => $entry->company_id.':'.$entry->resource_id);
        $actorDepartments = $this->departments($db)->where('member.user_id', $claims->actorId)
            ->get(['member.company_id', 'member.department_id'])->groupBy('company_id');
        // Group subjects resolve only against the tenant-local membership closure, maintained by the owning projection.
        $groupIds = $acl->flatten(1)->where('subject_type', 'group')->pluck('subject_id')
            ->merge($resources->flatten(1)->pluck('group_id')->filter())->unique()->all();
        $groups = $groupIds === [] ? collect() : $db->table('access.acc_node_ancestors')
            ->where('resource_type', 'group_membership')->where('descendant_id', $claims->actorId)
            ->where('depth', 1)->whereIn('ancestor_id', $groupIds)
            ->get(['company_id', 'ancestor_id'])->groupBy('company_id');
        $grants = array_column($items, 'grant', 'capability');
        $departments = PreResolvedOrgScopeCompiler::resolve($db, $claims->claims(), $pin, $grants);
        $scope = $this->database->scope();
        $subtree = $scope->scopeMode === ScopeMode::HoldingAll
            && in_array('holding_subtree', array_column($grants, 'data_scope'), true)
            ? explode(',', trim($db->scalar("SELECT org.resolve_visible_companies(?, ?, 'holding_subtree')::text",
                [$claims->actorId, $claims->companyId], false), '{}'))
            : $scope->visibleScopeIds;

        $resourceDepartments = $departments === [] ? [] : $this->resourceDepartments($db, $type, $resources, $ids);
        $ancestors = $departments === [] || $resourceDepartments === [] ? collect() : $db->table('org.org_dept_closure')
            ->where('company_id', $claims->companyId)
            ->whereIn('descendant_id', array_values(array_unique(array_merge(...array_values($resourceDepartments)))))
            ->get(['descendant_id', 'ancestor_id'])->groupBy('descendant_id');

        foreach ($items as $ref => $check) {
            $id = $check['resource_id'];
            $grant = $check['grant'];
            $capability = $check['capability'];
            $prefix = self::RESOURCE_CAPABILITIES[$type] ?? null;
            $rows = $resources->get($id, []);
            $reason = count($rows) === 0 ? 'rls_denied' : 'rbac_denied';
            if ($prefix !== null && str_starts_with($capability, $prefix)) {
                foreach ($rows as $resource) {
                    $company = $resource->company_id;
                    $subjectDepartments = ($actorDepartments->get($company) ?? collect())->pluck('department_id')->all();
                    $subjectGroups = ($groups->get($company) ?? collect())->pluck('ancestor_id')->all();
                    $entries = $acl->get($company.':'.$id, []);
                    $plan = $departments[$capability] ?? null;
                    $matches = false;
                    foreach ($resourceDepartments[$company.':'.$id] ?? [] as $department) {
                        if ($plan !== null && PreResolvedOrgScopeCompiler::matchesDepartment($plan, $department,
                            ($ancestors->get($department) ?? collect())->pluck('ancestor_id')->all())) {
                            $matches = true;
                            break;
                        }
                    }
                    if (!self::withinGrant($claims, $resource, $grant, $matches, $subtree, $scope->visibleScopeIds, $subjectGroups)) {
                        continue;
                    }
                    $reason = 'acl_denied';
                    if (self::allowsAcl($entries, $claims, $subjectDepartments, $subjectGroups, self::isRead($grant['action']))) {
                        $reason = null;
                        break;
                    }
                }
            }
            $results[$ref]['allowed'] = $reason === null;
            $results[$ref]['deny_reason'] = $reason;
            $results[$ref]['effective_scope'] = $reason === null ? self::effectiveScope($grant['data_scope'], $scope->scopeMode) : 'none';
        }
    }

    private static function effectiveScope(string $grant, ScopeMode $mode): string
    {
        if (!in_array($grant, ['holding_subtree', 'holding_all'], true)) {
            return $grant;
        }

        return match ($mode) {
            ScopeMode::Scoped => 'company',
            ScopeMode::HoldingSubtree => 'holding_subtree',
            ScopeMode::HoldingAll => $grant,
            ScopeMode::System => 'none',
        };
    }

    private function resources(Connection $db, string $type, array $ids): ?Builder
    {
        return match ($type) {
            'org_company' => $db->table('org.org_companies')->whereIn('id', $ids)->whereNull('deleted_at')
                ->select('id as resource_id', 'id as company_id'),
            'org_department' => $db->table('org.org_departments')->whereIn('id', $ids)->whereNull('deleted_at')
                ->select('id as resource_id', 'company_id', 'id as department_id', 'head_user_id as owner_id'),
            'org_user' => $db->table('org.org_company_members as member')
                ->join('org.org_users as person', 'person.id', '=', 'member.user_id')
                ->whereIn('member.user_id', $ids)->whereNull('member.deleted_at')->whereNull('person.deleted_at')
                ->select('member.user_id as resource_id', 'member.company_id', 'member.user_id as owner_id'),
            'crm_deal' => self::hasRelation($db, 'crm.crm_deals')
                ? $db->table('crm.crm_deals as entity')->leftJoin('crm.crm_stages as stage', static fn ($join) =>
                    $join->on('stage.id', '=', 'entity.stage_id')->on('stage.company_id', '=', 'entity.company_id'))
                    ->whereIn('entity.id', $ids)->whereNull('entity.archived_at')->select('entity.id as resource_id', 'entity.company_id',
                        'entity.owner_id', 'entity.owner_department_id as department_id', 'entity.pipeline_id', 'stage.code as stage')
                : null,
            'tsk_task' => self::hasRelation($db, 'tasks.tsk_tasks')
                ? $db->table('tasks.tsk_tasks as task')->leftJoin('tasks.tsk_projects as project', static fn ($join) =>
                    $join->on('project.id', '=', 'task.project_id')->on('project.company_id', '=', 'task.company_id'))
                    ->whereIn('task.id', $ids)->select('task.id as resource_id', 'task.company_id', 'task.author_id',
                        'task.assignee_id as owner_id', 'task.department_id', 'project.group_id')
                    ->selectRaw('EXISTS (SELECT 1 FROM tasks.tsk_task_coassignees co
                        WHERE co.company_id = task.company_id AND co.task_id = task.id
                        AND co.user_id = ?) AS coassigned', [$this->database->scope()->actorId])
                : null,
            'vertical_object' => self::hasRelation($db, 'vert_construction.cns_objects')
                ? $db->table('vert_construction.cns_objects as entity')->whereIn('entity.id', $ids)
                    ->select('entity.id as resource_id', 'entity.company_id')
                : null,
            default => null,
        };
    }

    private static function hasRelation(Connection $db, string $table): bool
    {
        return $db->scalar('SELECT pg_catalog.to_regclass(?) IS NOT NULL', [$table], false) === true;
    }

    private function aclRows(Connection $db, string $type, array $ids): Builder
    {
        return $db->table('access.acc_resource_acls')->where('resource_type', $type)->whereIn('resource_id', $ids)
            ->whereRaw('(expires_at IS NULL OR expires_at > pg_catalog.statement_timestamp())');
    }

    private function departments(Connection $db): Builder
    {
        return $db->table('org.org_department_members as member')->join('org.org_departments as department', static fn ($join) =>
            $join->on('department.id', '=', 'member.department_id')->on('department.company_id', '=', 'member.company_id'))
            ->whereNull('department.deleted_at');
    }

    private function resourceDepartments(Connection $db, string $type, Collection $resources, array $ids): array
    {
        if ($type === 'org_user') {
            $members = $this->departments($db)->whereIn('member.user_id', $ids)
                ->get(['member.company_id', 'member.user_id as resource_id', 'member.department_id']);
        } else {
            $members = $resources->flatten(1)->filter(static fn (object $row): bool => isset($row->department_id));
        }
        $departments = [];
        foreach ($members as $member) {
            $departments[$member->company_id.':'.$member->resource_id][] = $member->department_id;
        }

        return $departments;
    }

    private static function withinGrant(WireContext $claims, object $resource, array $grant, bool $inDepartment,
        array $subtree, array $visible, array $groups,
    ): bool
    {
        $condition = $grant['condition'];
        if (array_diff_key($condition, array_flip(['dept_membership_filter', 'tree_from_all_memberships',
            'task_assignee_only', 'task_accept_author_only', 'task_accept_author_or_perm', 'include_member_of_group'])) !== []) {
            return false;
        }
        $stages = $grant['stage_scope'];
        if ($stages !== []) {
            $stageRule = $stages['pipelines'][$resource->pipeline_id ?? ''] ?? $stages['default'] ?? [];
            if ($grant['action'] === 'move_stage' || !in_array($resource->stage ?? null, $stageRule['visible_stages'] ?? [], true)) {
                return false;
            }
        }
        $company = $resource->company_id;
        $sameCompany = $company === $claims->companyId;
        $own = ($resource->owner_id ?? null) === $claims->actorId;
        $author = ($resource->author_id ?? null) === $claims->actorId;
        $task = $grant['module_key'] === 'tsk' && $grant['entity_key'] === 'task';
        if (($condition['task_assignee_only'] ?? false) === true && !($task && $own)
            || ($condition['task_accept_author_only'] ?? false) === true && !($task && $author)
            || ($task && in_array($grant['action'], ['submit', 'complete'], true) && !$own)) {
            return false;
        }
        if ($sameCompany && (($condition['task_accept_author_or_perm'] ?? false) === true && $task && $author
            || ($condition['include_member_of_group'] ?? false) === true && in_array($resource->group_id ?? null, $groups, true))) {
            return true;
        }

        return match ($grant['data_scope']) {
            'own' => $sameCompany && (($condition['task_accept_author_only'] ?? false) === true ? $author : $own),
            'coassignee' => $sameCompany && ($own || ($resource->coassigned ?? false) === true),
            'department', 'department_tree' => $sameCompany && $inDepartment,
            'company' => $sameCompany,
            'holding_subtree' => in_array($company, $subtree, true),
            'holding_all' => in_array($company, $visible, true),
            default => false,
        };
    }

    private static function allowsAcl(iterable $entries, WireContext $claims, array $departments, array $groups, bool $read): bool
    {
        $hasAcl = false;
        foreach ($entries as $entry) {
            $hasAcl = true;
            if (!$entry->active) {
                continue;
            }
            $subject = match ($entry->subject_type) {
                'user' => $entry->subject_id === $claims->actorId,
                'role' => $entry->subject_id === $claims->activeRoleId,
                'department' => in_array($entry->subject_id, $departments, true),
                'group' => in_array($entry->subject_id, $groups, true),
                default => false,
            };
            if ($subject && (in_array($entry->access_level, ['write', 'owner'], true) || ($read && $entry->access_level === 'read'))) {
                return true;
            }
        }

        return !$hasAcl;
    }

    private static function isRead(string $action): bool
    {
        return in_array(explode('_', $action, 2)[0], ['read', 'view', 'get', 'list', 'search', 'export', 'download'], true);
    }

    private function activeRole(Connection $db, WireContext $claims, ?array $session = null): ?object
    {
        // Wire identifies a user actor. Only HTTP admission can identify an API key or a specific session.
        [$type, $principalId] = $session ?? ['user', $claims->actorId];
        $sql = <<<'SQL'
            SELECT s.active_role_id, a.department_id, u.seat_state
            FROM access.acc_active_role_sessions s
            JOIN access.acc_user_role_assignments a ON a.id = s.assignment_id
            JOIN access.acc_roles r ON r.id = s.active_role_id
            JOIN access.acc_epoch_fence f ON f.principal_type = s.principal_type
                AND f.principal_id = s.principal_id AND f.company_id = s.company_id
            JOIN org.org_users u ON u.id = ? AND u.status = 'active'
                AND u.deleted_at IS NULL AND u.seat_state <> 'deactivated'
            JOIN org.org_company_members m ON m.user_id = u.id AND m.company_id = s.company_id AND m.deleted_at IS NULL
            JOIN org.org_tree_meta h ON h.id = 1 AND h.hierarchy_epoch = ?
            WHERE s.company_id = ? AND s.active_role_id = ? AND r.code = ? AND r.role_revision = ?
                AND s.principal_type = ? AND s.principal_id = ? AND f.access_epoch = ?
                AND NOT r.is_archived AND r.deleted_at IS NULL AND r.azguard_panel = 'crm'
                AND (r.company_id IS NULL OR r.company_id = s.company_id)
                AND s.invalidated_at IS NULL AND a.revoked_at IS NULL
                AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.statement_timestamp())
                AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp())
            SQL;
        $bindings = [$claims->actorId, $claims->orgEpoch, $claims->companyId, $claims->activeRoleId, $claims->activeRoleSlug,
            $claims->roleRevision, $type, $principalId, $claims->accessEpoch];
        if ($session !== null) {
            $sql .= ' AND s.session_key = ? AND s.session_epoch = ? AND s.channel = ?';
            $bindings = [...$bindings, ...array_slice($session, 2)];
        }

        $rows = $db->select("SELECT DISTINCT active_role_id, department_id, seat_state
            FROM ({$sql} FOR SHARE OF s, a, f NOWAIT) AS sessions LIMIT 2", $bindings, false);

        return count($rows) === 1 ? $rows[0] : null;
    }

    private function boundConnection(WireContext $claims, ?WireDeadlineBudget $deadline, int $timeout): Connection
    {
        $scope = $this->database->scope();
        if ($scope->binding === null || $scope->scopeMode->isSystem() || $scope->accountId !== $claims->accountId
            || $scope->incarnation !== $claims->incarnation || $scope->scopeId !== $claims->companyId
            || $scope->actorId !== $claims->actorId || $scope->activeRoleId !== $claims->activeRoleId
            || $scope->activeRoleSlug !== $claims->activeRoleSlug || $scope->scopeMode !== $claims->companyMode
            || min($claims->roleRevision, $claims->accessEpoch, $claims->orgEpoch) < 1) {
            throw new WireError('tenant_scope_mismatch', 403, 'The signed context does not match the bound tenant.');
        }
        $db = $this->database->connection();
        if ($deadline !== null) {
            $db->scalar("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [(string) min($timeout, $deadline->statementTimeoutMs())], false);
        }

        return $db;
    }

    private function policyRow(Connection $db, string $account): object
    {
        return $db->table('org.org_entitlement_cache')->where('id', 1)->where('account_id', $account)
            ->first(['payload_jcs', 'key_id', 'ed25519_sig']) ?? throw self::unavailable();
    }

    private function policyHash(array $policy): string
    {
        return hash('sha256', $this->jcs->canonicalize(json_encode((object) $policy, JSON_THROW_ON_ERROR), zeroFloat: true));
    }

    public static function unavailable(): WireError
    {
        return new WireError('acl_authority_unavailable', 503, 'The current access authority is unavailable.', true);
    }
}
