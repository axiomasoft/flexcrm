<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Fls;

use AzGuard\Exceptions\Changes\UnknownPermissionException;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Server\PolicyEpochDriftException;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Application\AccessExplainService;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Application\Ports\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Application\Ports\RoleRepository;
use FlexCrm\Modules\Access\Application\Services\RoleAntiEscalationGuard;
use FlexCrm\Modules\Access\Application\Services\RoleMutationCoordinator;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\Repositories\ExplainObjectAccessRepository;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\MemberAuthority;

final readonly class MemberAuthorityAdapter implements MemberAuthority
{
    private const array FIELDS = [
        'org.member.invite' => ['delivery_email', 'target_role_id', 'department_id', 'expires_in_seconds', 'reason',
            'id', 'company_id', 'status', 'expires_at', 'etag', 'delivery_status', 'operationId', 'accepted_by_identity_id'],
        'org.member.edit' => ['user_id', 'previewRef', 'membershipETag', 'companyId', 'currentVersion', 'canRemove',
            'reasons', 'impact', 'impact.roleCount', 'impact.departmentCount', 'impact.headCount', 'roles'],
    ];

    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $pipeline,
        private EpochFenceRevalidator $fences,
        private FieldPolicyEnforcer $fields,
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private RoleMutationCoordinator $changes,
        private CompiledPermissionCatalog $catalog,
        private ExplainObjectAccessRepository $visibility,
    ) {}

    public function prepare(AccessProof $proof, string $permission, ?array $input = null): Closure
    {
        $project = self::authorize(fn () => $this->prepareProjection($proof, $permission, $input));

        return static fn (array $body = []): array => self::authorize(static fn () => $project($body));
    }

    private static function authorize(Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (WireError $error) {
            throw AccessControlProblems::fromCode($error->errorCode, $error->status, retryable: $error->retryable);
        } catch (UnknownPermissionException) {
            throw AccessControlProblems::fromCode('role_assignment_forbidden', 403);
        } catch (PolicyEpochDriftException) {
            throw AccessControlProblems::fromCode('authorization_changed', 409, retryable: true);
        }
    }

    private function prepareProjection(AccessProof $proof, string $permission, ?array $input): Closure
    {
        $grant = $this->prepareGrant($proof, $permission, $input);
        $matrix = null;
        if (isset($input['target_role_id'])) {
            $matrix = $this->pipeline->execute($grant, fn () => $this->roleState($grant->companyId, $input['target_role_id'], lock: false));
            $this->changes->assertPreviewAllowed($grant, 'grant', $matrix);
        }

        return function (array $body = []) use ($grant, $matrix, $input): array {
            $db = $this->database->connection();
            $this->fences->revalidate($grant, $db, wire: true);
            if ($matrix !== null && $matrix != $this->roleState($grant->companyId, $input['target_role_id'])) {
                throw AccessControlProblems::fromCode('authorization_changed', 409);
            }
            if (isset($input['department_id'])) {
                $actor = new AccessEvaluationContext($grant->accountId, $this->database->scope()->incarnation,
                    $grant->companyId, ScopeMode::Scoped, $grant->actorId, $grant->activeRoleId, $grant->activeRoleSlug,
                    $grant->roleRevision, $grant->policyEpoch, $grant->accessEpoch, $grant->hierarchyEpoch);
                $this->visibility->assertVisible($db, $actor, null, $matrix['actor_matrix'], 'org.department.view',
                    'org_department', $input['department_id']);
            }

            return $this->fields->projectRead($grant->fields, $body);
        };
    }

    public function prepareRoleOptions(AccessProof $proof): Closure
    {
        $grant = self::authorize(fn () => $this->prepareGrant($proof, 'org.member.invite', null));

        $eligible = [];
        if ($grant->fields->mode('target_role_id') === FieldPolicyMode::ReadWrite) {
            $candidates = self::authorize(fn () => $this->pipeline->execute($grant, fn () => $this->candidateRoles($grant)));
            foreach ($candidates as $state) {
                try {
                    self::authorize(fn () => $this->changes->assertPreviewAllowed($grant, 'grant', $state));
                } catch (DomainProblem $error) {
                    if (in_array($error->httpStatus(), [403, 404], true)) {
                        continue;
                    }
                    throw $error;
                }

                $eligible[] = $state;
                if (count($eligible) === 100) {
                    break;
                }
            }
        }

        return fn (): array => self::authorize(function () use ($grant, $eligible): array {
            $this->fences->revalidate($grant, $this->database->connection(), wire: true);
            $result = [];
            foreach ($eligible as $state) {
                $role = $state['target'];
                if ($state != $this->roleState($grant->companyId, $role->id, lock: false)) {
                    throw AccessControlProblems::fromCode('authorization_changed', 409, retryable: true);
                }

                $projected = $this->fields->projectRead($grant->fields, ['target_role_id' => $role->id]);
                if (($projected['target_role_id'] ?? null) !== $role->id) {
                    continue;
                }
                $label = match ($role->is_system ? $role->code : null) {
                    MemberAuthority::ADMIN_ROLE => 'Администратор компании',
                    'department_head' => 'Руководитель подразделения',
                    'employee' => 'Сотрудник',
                    'auditor' => 'Аудитор',
                    default => 'Роль '.(count($result) + 1),
                };
                $result[] = ['id' => $role->id, 'label' => $label];
            }

            return $result;
        });
    }

    private function candidateRoles(PreparedAuthorization $grant): array
    {
        $states = [];
        foreach ($this->roles->listRoles($this->database->connection(), $grant->companyId) as $role) {
            try {
                $state = $this->roleState($grant->companyId, $role->id, lock: false);
                $this->assertAssignableState($state);
            } catch (DomainProblem $error) {
                if (in_array($error->httpStatus(), [403, 404], true)) {
                    continue;
                }
                throw $error;
            }
            $states[] = $state;
        }

        return $states;
    }

    private function prepareGrant(AccessProof $proof, string $permission, ?array $input): PreparedAuthorization
    {
        if (!$proof->allows($permission) || !isset(self::FIELDS[$permission])) {
            throw AccessControlProblems::fromCode('authorization_denied', 403);
        }
        $grant = $this->pipeline->prepare($permission, self::FIELDS[$permission], 'plan:base', $input,
            resource: ['company_id' => $proof->companyId()]);
        if ($grant->staleEntitlements || $grant->dataScope !== 'company' || $grant->stageScope !== [] || $grant->condition !== []
            || !in_array($proof->companyId(), $grant->companyScopeIds, true) || $grant->companyId !== $proof->companyId()
            || $grant->actorId !== $proof->actorId() || $grant->activeRoleId !== $proof->roleId()
            || $grant->roleRevision !== $proof->roleRevision() || $grant->accessEpoch !== $proof->accessEpoch()
            || $grant->policyEpoch !== $proof->policyEpoch() || $grant->hierarchyEpoch !== $proof->orgEpoch()
            || $grant->sessionEpoch !== $proof->sessionEpoch()) {
            throw AccessControlProblems::fromCode('authorization_changed', 403);
        }
        return $grant;
    }

    private function roleState(string $company, string $role, bool $lock = true): array
    {
        $scope = $this->database->scope();
        $db = $this->database->connection();
        $actor = $this->roles->findRole($db, $company, $scope->activeRoleId, $lock);
        $target = $this->roles->findRole($db, $company, $role, $lock);
        if ($scope->scopeId !== $company || $target->account_id !== $scope->accountId || $actor->account_id !== $scope->accountId
            || $target->required_app_slot !== null || $target->hierarchy_rank <= $actor->hierarchy_rank) {
            throw AccessControlProblems::fromCode('role_assignment_forbidden', 403);
        }

        $matrix = $this->roles->matrix($db, $role);
        foreach ($matrix as $key => $grant) {
            if ($grant['effect'] === 'allow' && $this->catalog->entryForKeyOrAlias($key) === null) {
                throw AccessControlProblems::fromCode('role_assignment_forbidden', 403);
            }
        }

        return [
            'actor' => $actor, 'target' => $target, 'ceiling' => $target->scope_ceiling,
            'matrix' => $matrix, 'actor_matrix' => $this->roles->matrix($db, $actor->id),
        ];
    }

    public function assertAssignable(string $company, string $role): void
    {
        $this->assertAssignableState($this->roleState($company, $role));
    }

    private function assertAssignableState(array $state): void
    {
        $actor = $state['actor'];
        $grant = $state['actor_matrix']['org.member.invite'] ?? [];
        if (($grant['effect'] ?? null) !== 'allow' || $grant['data_scope'] !== 'company'
            || $grant['condition'] !== [] || $grant['stage_scope'] !== []) {
            throw AccessControlProblems::fromCode('role_assignment_forbidden', 403);
        }
        $db = $this->database->connection();
        $snapshot = $db->table('org.entitlement_cache')->where('account_id', $this->database->scope()->accountId)
            ->whereRaw('expires_at > statement_timestamp()')->value('payload_jcs');
        if (!$snapshot) {
            throw AccessControlProblems::fromCode('entitlement_snapshot_stale', 503, retryable: true);
        }
        $features = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR)['features'] ?? [];
        $licensed = [];
        foreach ($state['matrix'] as $key => $_) {
            $feature = AccessExplainService::featureFor($key);
            if ($feature === null || ($features[$feature] ?? false) === true) {
                $licensed[$key] = true;
            }
        }
        RoleAntiEscalationGuard::assertHierarchy($actor->hierarchy_rank, $state['target']->hierarchy_rank);
        RoleAntiEscalationGuard::assertCeilings($actor->scope_ceiling, $state['ceiling'], $state['actor_matrix'], $state['matrix'], $licensed);
    }

    public function grant(string $company, string $user, string $role, ?string $department, string $invitation): void
    {
        $this->assertAssignable($company, $role);
        $db = $this->database->connection();
        if (!$this->assignments->tryLockUserAccess($db, $user)) {
            throw AccessControlProblems::fromCode('command_in_progress', 409, retryable: true);
        }
        $this->assignments->assertActiveMemberAndDepartment($db, $company, $user, $department);
        $active = $db->table('access.user_role_assignments')->where('company_id', $company)
            ->where('principal_type', 'user')->where('principal_id', $user)->whereNull('revoked_at');
        if (!(clone $active)->where('role_id', $role)->where('department_id', $department)->exists()) {
            $this->assignments->insertAssignment($db, $invitation, $company, 'user', $user, $role, $department,
                $this->database->scope()->actorId, !$active->where('is_default', true)->exists());
        }
    }

    public function versions(string $company, array $users): array
    {
        return $this->database->connection()->table('access.epoch_fence')->where('company_id', $company)
            ->where('principal_type', 'user')->whereIn('principal_id', $users)->pluck('access_epoch', 'principal_id')->all();
    }

    public function preview(string $company, string $user): array
    {
        $db = $this->database->connection();
        $roles = $db->table('access.user_role_assignments as a')->join('access.roles as r', 'r.id', '=', 'a.role_id')
            ->where('a.company_id', $company)->where('a.principal_type', 'user')->whereNull('a.revoked_at')
            ->whereNull('r.deleted_at')->where('r.is_archived', false)->where('r.azguard_panel', 'crm')
            ->whereRaw('(a.expires_at IS NULL OR a.expires_at > statement_timestamp())');
        $owner = (clone $roles)->whereIn('r.code', [MemberAuthority::OWNER_ROLE, 'system_account_owner'])->where('r.is_system', true);
        $last = (clone $owner)->where('a.principal_id', $user)->exists() && !$owner
            ->join('org.company_members as m', 'm.user_id', '=', 'a.principal_id')->where('m.company_id', $company)
            ->join('org.users as u', 'u.id', '=', 'm.user_id')->whereNull('m.deleted_at')->whereNull('u.deleted_at')
            ->where('u.status', 'active')->where('u.seat_state', 'active')->where('a.principal_id', '<>', $user)
            ->whereNull('a.department_id')->whereNull('a.expires_at')->exists();

        return [
            'roles' => $roles->where('a.principal_id', $user)->orderBy('a.id')->get(['a.id', 'r.name', 'r.role_revision'])->all(),
            'version' => (int) ($this->versions($company, [$user])[$user] ?? 1), 'last' => $last,
        ];
    }

    public function seatPreset(array $claims): ?string
    {
        $slug = $claims['active_role_slug'] ?? null;
        $preset = is_string($slug) ? self::LEGACY_SEAT_PRESETS[$slug] ?? null : null;
        if ($preset === null) {
            return null;
        }

        // A queue worker runs under its registry identity. The pinned actor is the human
        // checked by verifyRemoval, or the issuer checked by the invitation mutation fence.
        $scope = $this->database->scope();
        $db = $this->database->connection();
        if ($db->transactionLevel() < 1 || $scope->scopeMode !== ScopeMode::Scoped
            || $scope->accountId !== $claims['account_id'] || $scope->incarnation !== $claims['incarnation']
            || $scope->scopeId !== $claims['company_id'] || $scope->scopeMode->value !== $claims['company_mode']
            || $claims['issuer_cell'] !== 'crm' || $claims['audience_cell'] !== 'central') {
            return null;
        }
        $samePrincipal = $scope->actorId === $claims['actor_id'] && $scope->activeRoleId === $claims['active_role_id']
            && $scope->activeRoleSlug === $slug;
        $role = $db->selectOne(<<<'SQL'
            SELECT r.id FROM access.roles r
            JOIN access.user_role_assignments a ON a.role_id = r.id AND a.principal_type = 'user'
            JOIN access.epoch_fence f ON f.company_id = a.company_id AND f.principal_id = a.principal_id
              AND f.principal_type = a.principal_type
            JOIN access.role_permissions p ON p.account_id = r.account_id AND p.role_id = r.id
              AND p.permission_key = 'org.seats.manage' AND p.effect = 'allow' AND p.company_id IS NULL
              AND p.data_scope IN ('company', 'holding_all')
              AND coalesce(p.stage_scope_json, '{}'::jsonb) = '{}'::jsonb
              AND coalesce(p.condition_json, '{}'::jsonb) = '{}'::jsonb
            JOIN org.company_members m ON m.company_id = a.company_id AND m.user_id = a.principal_id
            JOIN org.users u ON u.id = m.user_id
            JOIN org.entitlement_cache e ON e.id = 1 AND e.account_id = r.account_id
            JOIN org.tree_meta t ON t.id = 1
            WHERE (?::boolean OR session_user = 'crm_core_worker')
              AND r.account_id = ? AND r.id = ? AND r.code = ? AND r.slug = r.code AND r.archetype = ?
              AND r.is_system AND r.company_id IS NULL AND r.azguard_panel = 'crm' AND r.required_app_slot IS NULL
              AND r.deleted_at IS NULL AND NOT r.is_archived AND r.role_revision = ?
              AND a.company_id = ? AND a.principal_id = ? AND a.department_id IS NULL AND a.revoked_at IS NULL
              AND (a.expires_at IS NULL OR a.expires_at > statement_timestamp())
              AND f.access_epoch = ? AND e.policy_epoch = ? AND greatest(t.hierarchy_epoch, f.org_scope_epoch) = ?
              AND m.deleted_at IS NULL AND u.status = 'active' AND u.deleted_at IS NULL AND u.seat_state = 'active'
              AND NOT EXISTS (SELECT FROM access.role_permissions deny WHERE deny.role_id = r.id
                    AND deny.permission_key = p.permission_key AND deny.effect = 'deny')
            FOR SHARE OF r, a, f, p NOWAIT
            SQL, [$samePrincipal, $scope->accountId, $claims['active_role_id'], $slug, str_replace('.', '_', $preset),
                $claims['role_revision'], $scope->scopeId, $claims['actor_id'], $claims['access_epoch'],
                $claims['policy_epoch'], $claims['org_epoch']], false);

        return $role === null ? null : $preset;
    }

    public function verifyRemoval(array $claims, string $user, int $sessionEpoch, string $sessionKey): void
    {
        $db = $this->database->connection();
        $scope = $this->database->scope();
        $company = $scope->scopeId;
        if ($scope->scopeMode !== ScopeMode::Scoped || $claims['company_id'] !== $company || $scope->accountId !== $claims['account_id']
            || $scope->incarnation !== $claims['incarnation'] || $sessionEpoch < 1 || $sessionKey === '') {
            throw AccessControlProblems::fromCode('tenant_scope_mismatch', 403);
        }
        $row = $db->selectOne(<<<'SQL'
            SELECT a.department_id FROM access.active_role_sessions s
            JOIN access.user_role_assignments a ON a.id = s.assignment_id AND a.company_id = s.company_id
              AND a.role_id = s.active_role_id AND a.principal_id = s.principal_id AND a.principal_type = 'user'
            JOIN access.roles r ON r.id = s.active_role_id AND r.account_id = s.account_id
            JOIN access.epoch_fence f ON f.company_id = s.company_id AND f.principal_id = s.principal_id AND f.principal_type = 'user'
            JOIN org.company_members m ON m.company_id = s.company_id AND m.user_id = s.principal_id
            JOIN org.users u ON u.id = s.principal_id
            JOIN org.entitlement_cache e ON e.account_id = s.account_id AND e.expires_at > statement_timestamp()
            WHERE s.account_id = ? AND s.company_id = ? AND s.principal_id = ? AND s.principal_type = 'user'
              AND s.channel = 'web_session' AND s.session_key = ? AND s.session_epoch = ? AND s.invalidated_at IS NULL
              AND (s.expires_at IS NULL OR s.expires_at > statement_timestamp()) AND a.revoked_at IS NULL
              AND (a.expires_at IS NULL OR a.expires_at > statement_timestamp())
              AND r.id = ? AND r.code = ? AND r.role_revision = ? AND s.bound_role_revision = r.role_revision
              AND r.azguard_panel = 'crm' AND r.deleted_at IS NULL AND NOT r.is_archived
              AND f.access_epoch = ? AND e.policy_epoch = ? AND (SELECT hierarchy_epoch FROM org.tree_meta WHERE id=1) = ?
              AND m.deleted_at IS NULL AND u.status = 'active' AND u.deleted_at IS NULL AND u.seat_state = 'active'
            FOR SHARE OF s,a,f,m NOWAIT
            SQL, [$scope->accountId, $company, $claims['actor_id'], $sessionKey, $sessionEpoch,
                $claims['active_role_id'], $claims['active_role_slug'], $claims['role_revision'],
                $claims['access_epoch'], $claims['policy_epoch'], $claims['org_epoch']], false);
        $matrix = $this->roles->matrix($db, $claims['active_role_id']);
        $grant = $matrix['org.member.edit'] ?? [];
        if (!$row || ($grant['effect'] ?? null) !== 'allow' || $grant['data_scope'] !== 'company'
            || $grant['condition'] !== [] || $grant['stage_scope'] !== []) {
            throw AccessControlProblems::fromCode('authorization_changed', 403);
        }
        $actor = new AccessEvaluationContext($scope->accountId, $scope->incarnation, $company, ScopeMode::Scoped,
            $claims['actor_id'], $claims['active_role_id'], $claims['active_role_slug'], $claims['role_revision'],
            $claims['policy_epoch'], $claims['access_epoch'], $claims['org_epoch']);
        $this->visibility->assertVisible($db, $actor, $row->department_id, $matrix, 'org.member.view', 'org_user', $user);
    }

    public function revoke(string $company, string $user): int
    {
        $db = $this->database->connection();
        if (!$this->assignments->tryLockUserAccess($db, $user)) {
            throw AccessControlProblems::fromCode('command_in_progress', 409, retryable: true);
        }
        $rows = $db->table('access.user_role_assignments')->where('company_id', $company)->where('principal_type', 'user')
            ->where('principal_id', $user)->whereNull('revoked_at')->orderBy('id')->lock('FOR UPDATE NOWAIT')->pluck('id');
        foreach ($rows as $id) {
            $this->assignments->revokeAssignment($db, $id, $company, 'user', $user);
        }
        $db->table('access.active_role_sessions')->where('company_id', $company)->where('principal_id', $user)
            ->where('principal_type', 'user')->whereNull('invalidated_at')->increment('session_epoch', 1, [
                'invalidated_at' => $db->raw('clock_timestamp()'), 'invalidation_reason' => 'assignment_revoked',
            ]);

        return (int) ($this->versions($company, [$user])[$user] ?? 1);
    }
}
