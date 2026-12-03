<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Changes\Change;
use AzGuard\Changes\ChangeRecord;
use AzGuard\Contracts\Changes\ChangeParticipant;
use AzGuard\Contracts\Changes\OwnedRowsWriter;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\Guards\AntiEscalationPolicyGuard;

/**
 * Live `AzGuard\Contracts\Changes\ChangeParticipant` intercepting `GrantManager` / `PermissionManager`
 * write operations inside `Tx1` (`ADR-N18`, `S05 §2.1`):
 * 1. Fails closed (`403 access.privilege_escalation_denied`) when tenant/actor/active role cannot be resolved.
 * 2. Runs `AntiEscalationPolicyGuard` to block self-role mutation and privilege/FLS escalation.
 * 3. Monotonically increments `role_epoch` (and `policy_epoch` for permission mutations) in the same `Tx1`.
 */
final readonly class AntiEscalationChangeParticipant implements ChangeParticipant
{
    /**
     * @param ?Closure(string $accountId, string $actorId): ?string $actorActiveRoleResolver
     */
    public function __construct(
        private AntiEscalationPolicyGuard $guard,
        private RoleRepository $roles,
        private ActiveRoleSessionRepository $sessions,
        private EpochFenceRepository $epochs,
        private ?Closure $actorActiveRoleResolver = null,
    ) {}

    public function tables(): array
    {
        return [];
    }

    /**
     * @param non-empty-list<ChangeRecord> $records
     */
    public function record(array $records, OwnedRowsWriter $rows): void
    {
        foreach ($records as $record) {
            $change = $record->change;
            $accountId = $change->scope->tenant->id();
            $actorId = $change->actor?->id;

            if ($accountId === null || $accountId === '' || $actorId === null || $actorId === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.privilege_escalation_denied',
                    detail: 'Account and actor identity are required for access policy mutations.',
                );
            }

            $actorActiveRoleId = $this->resolveActorActiveRoleId($accountId, $actorId);
            if ($actorActiveRoleId === null || $actorActiveRoleId === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.privilege_escalation_denied',
                    detail: 'Actor active role could not be resolved for access policy mutation.',
                    context: ['account_id' => $accountId, 'actor_id' => $actorId],
                );
            }

            $targetRoleId = $this->resolveTargetRoleId($accountId, $change);
            $effectiveTargetId = $targetRoleId ?? ($change->permission !== null ? ($change->subject?->id() ?? '') : '');

            $actorPerms = $this->loadGuardPermissionMap($accountId, $actorActiveRoleId);
            $targetPerms = $this->extractProposedPermissions($accountId, $targetRoleId, $change);

            $this->guard->assertCanMutateRole(
                actorActiveRoleId: $actorActiveRoleId,
                targetRoleId: $effectiveTargetId,
                actorPermissions: $actorPerms,
                targetPermissions: $targetPerms,
            );

            $subjectId = $change->subject?->id();
            if ($subjectId !== null && $subjectId !== '') {
                $this->epochs->bumpRoleEpoch($accountId, $subjectId);
            }
            if ($change->isAction() || $change->permission !== null) {
                $this->epochs->bumpPolicyEpoch($accountId);
            }
        }
    }

    private function resolveTargetRoleId(string $accountId, Change $change): ?string
    {
        $fieldRoleId = $change->fields['role_id'] ?? null;
        if (is_string($fieldRoleId) && $fieldRoleId !== '') {
            return $fieldRoleId;
        }

        if ($change->role !== null) {
            $role = $this->roles->findBySlug($accountId, $change->role->key());
            if ($role !== null && $role['id'] !== '') {
                return $role['id'];
            }
        }

        if ($change->subject?->type() === 'role' && $change->subject->id() !== '') {
            return $change->subject->id();
        }

        return null;
    }

    private function resolveActorActiveRoleId(string $accountId, string $actorId): ?string
    {
        if ($this->actorActiveRoleResolver !== null) {
            return ($this->actorActiveRoleResolver)($accountId, $actorId);
        }

        $activeSessions = $this->sessions->findActiveForUser($accountId, $actorId);

        return $activeSessions[0]['active_role_id'] ?? null;
    }

    /**
     * @return array<string, array{data_scope: string, fls_overrides?: array<string, string>, allowed_stage_ids?: ?list<string>}>
     */
    private function loadGuardPermissionMap(string $accountId, string $roleId): array
    {
        $map = [];
        foreach ($this->roles->permissionsForRole($accountId, $roleId) as $key => $record) {
            $fls = [];
            foreach ($record['fls_overrides'] as $field => $mode) {
                if (is_string($field) && is_string($mode)) {
                    $fls[$field] = $mode;
                }
            }

            $map[$key] = [
                'data_scope' => $record['data_scope'],
                'fls_overrides' => $fls,
                'allowed_stage_ids' => $record['allowed_stage_ids'],
            ];
        }

        return $map;
    }

    /**
     * @return array<string, array{data_scope: string, fls_overrides?: array<string, string>, allowed_stage_ids?: ?list<string>}>
     */
    private function extractProposedPermissions(string $accountId, ?string $targetRoleId, Change $change): array
    {
        $fields = $change->fields;
        if (is_array($fields['proposed_permissions'] ?? null)) {
            /** @var array<string, array{data_scope: string, fls_overrides?: array<string, string>, allowed_stage_ids?: ?list<string>}> $proposed */
            $proposed = $fields['proposed_permissions'];
        } else {
            $proposed = $targetRoleId !== null && $targetRoleId !== ''
                ? $this->loadGuardPermissionMap($accountId, $targetRoleId)
                : [];
        }

        if ($change->permission !== null) {
            $permKey = $change->permission->local();
            if ($change->type->isRevocation()) {
                unset($proposed[$permKey]);

                return $proposed;
            }

            $dataScope = $fields['data_scope'] ?? null;
            if (!is_string($dataScope) || $dataScope === '') {
                $existingProposedScope = is_array($fields['proposed_permissions'] ?? null)
                    && is_array($fields['proposed_permissions'][$permKey] ?? null)
                    ? ($fields['proposed_permissions'][$permKey]['data_scope'] ?? null)
                    : null;

                if (!is_string($existingProposedScope) || $existingProposedScope === '') {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'access.privilege_escalation_denied',
                        detail: sprintf('Permission grant "%s" requires an explicit data_scope.', $permKey),
                        context: ['permission_key' => $permKey],
                    );
                }

                $dataScope = $existingProposedScope;
            }

            $flsOverrides = $proposed[$permKey]['fls_overrides'] ?? [];
            if (is_array($fields['fls_overrides'] ?? null)) {
                $flsOverrides = [];
                foreach ($fields['fls_overrides'] as $field => $mode) {
                    if (is_string($field) && is_string($mode)) {
                        $flsOverrides[$field] = $mode;
                    }
                }
            }

            $allowedStageIds = $proposed[$permKey]['allowed_stage_ids'] ?? null;
            if (array_key_exists('allowed_stage_ids', $fields)) {
                if ($fields['allowed_stage_ids'] === null) {
                    $allowedStageIds = null;
                } elseif (is_array($fields['allowed_stage_ids'])) {
                    $allowedStageIds = [];
                    foreach ($fields['allowed_stage_ids'] as $stageId) {
                        if (is_string($stageId) && $stageId !== '') {
                            $allowedStageIds[] = $stageId;
                        }
                    }
                } else {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'access.privilege_escalation_denied',
                        detail: sprintf('Invalid allowed_stage_ids payload on permission "%s".', $permKey),
                        context: ['permission_key' => $permKey],
                    );
                }
            }

            $proposed[$permKey] = [
                'data_scope' => $dataScope,
                'fls_overrides' => $flsOverrides,
                'allowed_stage_ids' => $allowedStageIds,
            ];
        }

        return $proposed;
    }
}
