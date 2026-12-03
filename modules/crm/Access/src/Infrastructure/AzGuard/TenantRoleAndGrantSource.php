<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Attributes\AsSource;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\DescribesSchema;
use AzGuard\Contracts\Sources\DynamicRoleSource;
use AzGuard\Contracts\Sources\FiltersQueries;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\SourceDescription;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use DateTimeImmutable;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;

/**
 * Live `AzGuard\Contracts\Sources\DynamicRoleSource` backed by `access.acc_roles`,
 * `access.acc_role_permissions`, `access.acc_role_assignments`, `access.acc_active_role_sessions`,
 * and `access.acc_entity_shares` (`ADR-N18`, `S05 §2.1`).
 */
#[AsSource('flexcrm.dynamic_roles')]
final readonly class TenantRoleAndGrantSource implements DynamicRoleSource, ProvidesRoleGrants, DescribesSchema
{
    public const string SOURCE_ID = 'flexcrm.dynamic_roles';

    public function __construct(
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private ActiveRoleSessionRepository $sessions,
        private EpochFenceRepository $epochs,
    ) {}

    public function id(): string
    {
        return self::SOURCE_ID;
    }

    public function volatility(): Volatility
    {
        return Volatility::Volatile;
    }

    public function describe(Panel $panel, ?TenantRef $tenant = null): SourceDescription
    {
        return new SourceDescription(
            id: $this->id(),
            class: self::class,
            capabilities: [
                DynamicRoleSource::class,
                ProvidesGrants::class,
                ProvidesRoleGrants::class,
                FiltersQueries::class,
                DescribesSchema::class,
            ],
            dynamic: true,
            label: 'FlexCRM dynamic roles, ltree/resource assignments, and entity shares',
            volatility: $this->volatility(),
        );
    }

    public function catalogRevision(EvaluationContext $context): int|string
    {
        $accountId = $context->scope()->tenant->id();
        $actorId = $context->actor()->id;
        if ($accountId === null || $accountId === '' || $actorId === null || $actorId === '') {
            return '0:0:0000000000000000';
        }

        $vector = $this->epochs->readVector($accountId, $actorId);
        if ($vector === null) {
            return '0:0:0000000000000000';
        }

        return sprintf('%d:%d:%s', $vector['policy_epoch'], $vector['role_epoch'], $vector['catalog_hash']);
    }

    public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        $tenant = $context->scope()->tenant;
        $accountId = $tenant->id();
        if ($tenant->type() !== 'account' || $accountId === null || $accountId === '') {
            return;
        }

        $userId = $subject->id();
        $activeSession = $this->resolveActiveSession($accountId, $userId);
        $activeRoleId = $activeSession['active_role_id'] ?? null;

        if ($activeRoleId !== null && $activeRoleId !== '') {
            $role = $this->roles->findById($accountId, $activeRoleId);
            if ($role !== null && !$role['is_archived']) {
                $roleAssignments = $this->assignments->findActiveForUserAndRole($accountId, $userId, $activeRoleId);
                $rolePermissions = $this->roles->permissionsForRole($accountId, $activeRoleId);

                foreach ($roleAssignments as $assignment) {
                    $grantScope = $this->assignmentToAccessScope($tenant, $assignment);
                    if (!$this->scopeMatchesAny($grantScope, $scopes)) {
                        continue;
                    }

                    foreach ($rolePermissions as $permissionKey => $perm) {
                        if ($perm['data_scope'] === 'none') {
                            continue;
                        }

                        $allowedStages = $assignment['allowed_stage_ids'] ?? $perm['allowed_stage_ids'];
                        yield Grant::of(
                            pattern: PermissionPattern::of($context->panel()->id(), $permissionKey),
                            source: $this->id(),
                            scope: $grantScope,
                            role: RoleKey::of($context->panel()->id(), $role['slug']),
                            origin: 'active_role',
                            fields: [
                                'grant_origin' => 'active_role',
                                'role_id' => $activeRoleId,
                                'assignment_id' => $assignment['id'],
                                'scope_kind' => $assignment['scope_kind'],
                                'scope_company_id' => $assignment['scope_company_id'],
                                'scope_ltree' => $assignment['scope_ltree'],
                                'resource_ref' => $assignment['resource_ref'],
                                'data_scope' => $perm['data_scope'],
                                'fls_overrides' => $perm['fls_overrides'],
                                'allowed_stage_ids' => $allowedStages,
                                'supports_stage_scoping' => $allowedStages !== null,
                                'abac_caveat' => $perm['abac_caveat'],
                            ],
                        );
                    }
                }
            }
        }

        $companyId = $activeSession['bound_company_id'] ?? $this->extractCompanyIdFromContext($context);
        if ($companyId === null || $companyId === '') {
            return;
        }

        $shares = $this->assignments->findActiveSharesForSubject($accountId, $companyId, $userId);
        foreach ($shares as $share) {
            $shareScope = $this->resourceRefToAccessScope($tenant, $share['resource_ref']);
            if (!$this->scopeMatchesAny($shareScope, $scopes)) {
                continue;
            }

            $expiresAt = $share['expires_at'] === null ? null : new DateTimeImmutable($share['expires_at']);
            foreach ($share['permission_keys'] as $permissionKey) {
                yield Grant::of(
                    pattern: PermissionPattern::of($context->panel()->id(), $permissionKey),
                    source: $this->id(),
                    scope: $shareScope,
                    origin: 'entity_share',
                    expiresAt: $expiresAt,
                    fields: [
                        'grant_origin' => 'entity_share',
                        'share_id' => $share['id'],
                        'role_id' => $activeRoleId,
                        'company_id' => $share['company_id'],
                        'resource_ref' => $share['resource_ref'],
                        'grantee_kind' => $share['grantee_kind'],
                        'grantee_id' => $share['grantee_id'],
                        'data_scope' => 'assigned_object',
                    ],
                );
            }
        }
    }

    public function roleGrants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        $tenant = $context->scope()->tenant;
        $accountId = $tenant->id();
        if ($tenant->type() !== 'account' || $accountId === null || $accountId === '') {
            return;
        }

        $userId = $subject->id();
        $activeSession = $this->resolveActiveSession($accountId, $userId);
        $activeRoleId = $activeSession['active_role_id'] ?? null;
        if ($activeRoleId === null || $activeRoleId === '') {
            return;
        }

        $role = $this->roles->findById($accountId, $activeRoleId);
        if ($role === null || $role['is_archived']) {
            return;
        }

        foreach ($this->assignments->findActiveForUserAndRole($accountId, $userId, $activeRoleId) as $assignment) {
            $grantScope = $this->assignmentToAccessScope($tenant, $assignment);
            if (!$this->scopeMatchesAny($grantScope, $scopes)) {
                continue;
            }

            yield RoleContribution::of(
                role: RoleKey::of($context->panel()->id(), $role['slug']),
                scope: $grantScope,
                source: $this->id(),
                origin: 'active_role',
                fields: [
                    'grant_origin' => 'active_role',
                    'role_id' => $activeRoleId,
                    'assignment_id' => $assignment['id'],
                    'scope_kind' => $assignment['scope_kind'],
                    'scope_company_id' => $assignment['scope_company_id'],
                    'scope_ltree' => $assignment['scope_ltree'],
                    'resource_ref' => $assignment['resource_ref'],
                    'allowed_stage_ids' => $assignment['allowed_stage_ids'],
                ],
            );
        }
    }

    public function contextsCovering(
        SubjectRef $subject,
        PermissionKey $key,
        string $contextType,
        EvaluationContext $context,
    ): ?AssignmentScopeSelection {
        $tenant = $context->scope()->tenant;
        $accountId = $tenant->id();
        if ($tenant->type() !== 'account' || $accountId === null || $accountId === '') {
            return AssignmentScopeSelection::nowhere();
        }

        $userId = $subject->id();
        $activeSession = $this->resolveActiveSession($accountId, $userId);
        $activeRoleId = $activeSession['active_role_id'] ?? null;
        if ($activeRoleId === null || $activeRoleId === '') {
            return AssignmentScopeSelection::nowhere();
        }

        $role = $this->roles->findById($accountId, $activeRoleId);
        if ($role === null || $role['is_archived']) {
            return AssignmentScopeSelection::nowhere();
        }

        $rolePermissions = $this->roles->permissionsForRole($accountId, $activeRoleId);
        $perm = $rolePermissions[$key->local()] ?? null;
        if ($perm === null || $perm['data_scope'] === 'none') {
            return AssignmentScopeSelection::nowhere();
        }

        $witnesses = [];
        $refs = [];
        $isEverywhere = false;

        foreach ($this->assignments->findActiveForUserAndRole($accountId, $userId, $activeRoleId) as $assignment) {
            $scope = $this->assignmentToAccessScope($tenant, $assignment);
            $grant = Grant::of(
                pattern: PermissionPattern::of($context->panel()->id(), $key->local()),
                source: $this->id(),
                scope: $scope,
                role: RoleKey::of($context->panel()->id(), $role['slug']),
                origin: 'active_role',
                fields: [
                    'grant_origin' => 'active_role',
                    'role_id' => $activeRoleId,
                    'assignment_id' => $assignment['id'],
                    'scope_kind' => $assignment['scope_kind'],
                    'scope_company_id' => $assignment['scope_company_id'],
                    'scope_ltree' => $assignment['scope_ltree'],
                    'resource_ref' => $assignment['resource_ref'],
                    'data_scope' => $perm['data_scope'],
                    'allowed_stage_ids' => $assignment['allowed_stage_ids'] ?? $perm['allowed_stage_ids'],
                ],
            );

            if ($scope->context->isGlobal()) {
                $isEverywhere = true;
                $witnesses[] = $grant;
            } elseif ($scope->context->type() === $contextType) {
                $refs[] = $scope->context;
                $witnesses[] = $grant;
            }
        }

        if ($witnesses === []) {
            return AssignmentScopeSelection::nowhere();
        }

        return $isEverywhere
            ? AssignmentScopeSelection::everywhere($witnesses)
            : AssignmentScopeSelection::in($refs, $witnesses);
    }

    /**
     * @return array{
     *     account_id: string,
     *     session_id: string,
     *     user_id: string,
     *     active_role_id: ?string,
     *     fallback_role_id: ?string,
     *     active_assignment_id: ?string,
     *     bound_company_id: ?string,
     *     role_epoch: int,
     *     updated_at: string
     * }|null
     */
    private function resolveActiveSession(string $accountId, string $userId): ?array
    {
        $sessions = $this->sessions->findActiveForUser($accountId, $userId);

        return $sessions[0] ?? null;
    }

    /**
     * @param array<string, mixed> $assignment
     */
    private function assignmentToAccessScope(TenantRef $tenant, array $assignment): AccessScope
    {
        $kind = (string) $assignment['scope_kind'];

        return match ($kind) {
            'account', 'own' => AccessScope::in($tenant),
            'company' => AccessScope::in(
                $tenant,
                is_string($assignment['scope_company_id'] ?? null) && $assignment['scope_company_id'] !== ''
                    ? AssignmentScopeRef::of('company', $assignment['scope_company_id'])
                    : null,
            ),
            'department_subtree' => AccessScope::in(
                $tenant,
                is_string($assignment['scope_ltree'] ?? null) && $assignment['scope_ltree'] !== ''
                    ? AssignmentScopeRef::of('department_subtree', $this->boundedScopeId($assignment['scope_ltree']))
                    : null,
            ),
            'project', 'pipeline', 'resource' => is_string($assignment['resource_ref'] ?? null) && $assignment['resource_ref'] !== ''
                ? $this->resourceRefToAccessScope($tenant, $assignment['resource_ref'])
                : AccessScope::in($tenant),
            default => AccessScope::in($tenant),
        };
    }

    private function resourceRefToAccessScope(TenantRef $tenant, string $resourceRef): AccessScope
    {
        $parts = explode(':', $resourceRef, 2);
        if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
            return AccessScope::in($tenant, AssignmentScopeRef::of($parts[0], $this->boundedScopeId($parts[1])));
        }

        return AccessScope::in($tenant, AssignmentScopeRef::of('resource', $this->boundedScopeId($resourceRef)));
    }

    private function boundedScopeId(string $raw): string
    {
        return strlen($raw) <= 64 ? $raw : hash('sha256', $raw);
    }

    /**
     * @param list<AccessScope> $scopes
     */
    private function scopeMatchesAny(AccessScope $grantScope, array $scopes): bool
    {
        foreach ($scopes as $candidate) {
            if ($grantScope->equals($candidate)
                || ($grantScope->tenant->equals($candidate->tenant) && $grantScope->context->isGlobal())) {
                return true;
            }
        }

        return false;
    }

    private function extractCompanyIdFromContext(EvaluationContext $context): ?string
    {
        if ($context->scope()->context->type() === 'company') {
            return $context->scope()->context->id();
        }
        foreach ($context->scopes() as $ref) {
            if ($ref->type() === 'company') {
                return $ref->id();
            }
        }

        return null;
    }
}
