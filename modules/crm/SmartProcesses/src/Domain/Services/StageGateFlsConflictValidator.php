<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Prevents impossible workflows (`STAGE_GATE_FLS_CONFLICT`):
 * whenever FLS policies or stage gate rules are saved, asserts that no field required
 * to enter a stage (`required_fields`) is `hidden` or `read_only` for any role allowed
 * to execute that stage transition.
 */
final readonly class StageGateFlsConflictValidator
{
    public const string ERROR_CODE = 'smart_process.stage_gate_fls_conflict';

    /**
     * Validates all stage gate rules against the effective FLS policies.
     *
     * @param list<array{
     *     stage_id?: string,
     *     code?: string,
     *     stage_gate_rules: array<string, mixed>
     * }> $stages
     * @param list<array{
     *     field_uid: string,
     *     role_id: string,
     *     read_access: string,
     *     write_access: string
     * }> $flsPolicies
     *
     * @throws DomainProblem 422 (`smart_process.stage_gate_fls_conflict`) on any conflict
     */
    public function assertNoConflicts(array $stages, array $flsPolicies): void
    {
        /** @var array<string, array<string, array{read_access: string, write_access: string}>> $policiesByRoleAndField */
        $policiesByRoleAndField = [];
        /** @var array<string, true> $allPolicyRoles */
        $allPolicyRoles = [];

        foreach ($flsPolicies as $policy) {
            $roleId = $policy['role_id'];
            $fieldUid = $policy['field_uid'];
            $allPolicyRoles[$roleId] = true;
            $policiesByRoleAndField[$roleId][$fieldUid] = [
                'read_access' => $policy['read_access'],
                'write_access' => $policy['write_access'],
            ];
        }

        foreach ($stages as $stage) {
            $rules = $stage['stage_gate_rules'];
            $requiredFields = $rules['required_fields'] ?? [];
            if (! is_array($requiredFields) || $requiredFields === []) {
                continue;
            }

            $allowedRoles = $rules['allowed_role_ids'] ?? null;
            /** @var list<string> $targetRoles */
            $targetRoles = [];
            if (is_array($allowedRoles) && $allowedRoles !== []) {
                foreach ($allowedRoles as $roleId) {
                    if (is_string($roleId) && $roleId !== '') {
                        $targetRoles[] = $roleId;
                    }
                }
            } else {
                $targetRoles = array_keys($allPolicyRoles);
            }

            $stageLabel = (string) ($stage['code'] ?? $stage['stage_id'] ?? 'unknown');

            foreach ($targetRoles as $roleId) {
                $rolePolicies = $policiesByRoleAndField[$roleId] ?? [];
                foreach ($requiredFields as $fieldUid) {
                    if (! is_string($fieldUid) || $fieldUid === '') {
                        continue;
                    }
                    $policy = $rolePolicies[$fieldUid] ?? null;
                    if ($policy === null) {
                        continue;
                    }

                    $readBlocked = $policy['read_access'] === 'hidden';
                    $writeBlocked = $policy['write_access'] !== 'editable';

                    if ($readBlocked || $writeBlocked) {
                        throw new DomainProblem(
                            category: ProblemCategory::Validation,
                            errorCode: self::ERROR_CODE,
                            detail: sprintf(
                                'STAGE_GATE_FLS_CONFLICT: stage "%s" requires field "%s", which is %s/%s for role "%s".',
                                $stageLabel,
                                $fieldUid,
                                $policy['read_access'],
                                $policy['write_access'],
                                $roleId,
                            ),
                            context: [
                                'reason' => 'STAGE_GATE_FLS_CONFLICT',
                                'stage' => $stageLabel,
                                'field_uid' => $fieldUid,
                                'role_id' => $roleId,
                                'read_access' => $policy['read_access'],
                                'write_access' => $policy['write_access'],
                            ],
                        );
                    }
                }
            }
        }
    }
}
