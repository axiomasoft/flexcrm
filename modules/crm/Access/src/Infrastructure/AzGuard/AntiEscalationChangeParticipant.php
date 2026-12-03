<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Changes\ChangeRecord;
use AzGuard\Contracts\Changes\ChangeParticipant;
use AzGuard\Contracts\Changes\OwnedRowsWriter;
use Closure;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\Guards\AntiEscalationPolicyGuard;

/**
 * Live `AzGuard\Contracts\Changes\ChangeParticipant` intercepting `GrantManager` / `PermissionManager`
 * write operations inside `Tx1` (`ADR-N18`, `S05 §2.1`):
 * 1. Runs `AntiEscalationPolicyGuard` to block self-role mutation and privilege/FLS escalation.
 * 2. Monotonically increments `role_epoch` (and `policy_epoch` for permission mutations) in the same `Tx1`.
 * 3. Appends an atomic change audit record through `OwnedRowsWriter`.
 */
final readonly class AntiEscalationChangeParticipant implements ChangeParticipant
{
    public const string AUDIT_TABLE = 'role_epoch_audit';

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
        return [self::AUDIT_TABLE];
    }

    /**
     * @param non-empty-list<ChangeRecord> $records
     */
    public function record(array $records, OwnedRowsWriter $rows): void
    {
        $auditRows = [];

        foreach ($records as $record) {
            $change = $record->change;
            $accountId = $change->scope->tenant->id();
            $actorId = $change->actor?->id;
            $targetRoleId = is_string($change->fields['role_id'] ?? null) ? $change->fields['role_id'] : null;

            if ($accountId !== null && $accountId !== '' && $actorId !== null && $actorId !== '' && $targetRoleId !== null && $targetRoleId !== '') {
                $actorActiveRoleId = $this->resolveActorActiveRoleId($accountId, $actorId);
                if ($actorActiveRoleId !== null && $actorActiveRoleId !== '') {
                    $actorPerms = $this->loadGuardPermissionMap($accountId, $actorActiveRoleId);
                    $targetPerms = $this->extractProposedPermissions($accountId, $targetRoleId, $change->fields);

                    $this->guard->assertCanMutateRole(
                        actorActiveRoleId: $actorActiveRoleId,
                        targetRoleId: $targetRoleId,
                        actorPermissions: $actorPerms,
                        targetPermissions: $targetPerms,
                    );
                }
            }

            $newRoleEpoch = 0;
            $subjectId = $change->subject?->id();
            if ($accountId !== null && $accountId !== '') {
                if ($subjectId !== null && $subjectId !== '') {
                    $newRoleEpoch = $this->epochs->bumpRoleEpoch($accountId, $subjectId);
                }
                if ($change->isAction() || $change->permission !== null) {
                    $this->epochs->bumpPolicyEpoch($accountId);
                }
            }

            $auditRows[] = [
                'event_id' => $record->event->eventId,
                'change_type' => $change->type->value,
                'account_id' => $accountId,
                'actor_id' => $actorId,
                'subject_id' => $subjectId,
                'target_role_id' => $targetRoleId,
                'role_epoch' => $newRoleEpoch,
            ];
        }

        if ($auditRows !== []) {
            $rows->insert(self::AUDIT_TABLE, $auditRows);
        }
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
     * @param array<string, mixed> $fields
     * @return array<string, array{data_scope: string, fls_overrides?: array<string, string>, allowed_stage_ids?: ?list<string>}>
     */
    private function extractProposedPermissions(string $accountId, string $targetRoleId, array $fields): array
    {
        if (is_array($fields['proposed_permissions'] ?? null)) {
            /** @var array<string, array{data_scope: string, fls_overrides?: array<string, string>, allowed_stage_ids?: ?list<string>}> $proposed */
            $proposed = $fields['proposed_permissions'];

            return $proposed;
        }

        return $this->loadGuardPermissionMap($accountId, $targetRoleId);
    }
}
