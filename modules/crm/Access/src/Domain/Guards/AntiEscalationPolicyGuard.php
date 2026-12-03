<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Guards;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Domain\DataScope;
use FlexCrm\Modules\Access\Domain\PermissionKeyValidator;

/**
 * Incomparable Poset & FLS anti-escalation policy guard (`ADR-N18`, `S05 §1.2`, `S11`).
 *
 * Enforces:
 * 1. An actor may never mutate permissions of their own currently active role (`403 access.self_role_mutation_denied`).
 * 2. Every requested permission must be held by the actor's active role and grantable to custom roles.
 * 3. DataScope coverage uses the strict incomparable Poset `DataScope::covers()`
 *    (`Department`, `Coassignee`, and `AssignedObject` are pairwise incomparable).
 * 4. Every FLS field override satisfies `FieldPolicyMode::covers()`, and mandatory system-visible
 *    fields (`id`, `entity_type`, `updated_at`, `version`, or flagged `isMandatorySystemVisible = true`)
 *    cannot be downgraded to `Hidden` or `Masked` (`422`).
 *
 * @phpstan-type PermissionGrantSpec array{
 *     data_scope: DataScope|string,
 *     fls_overrides?: array<string, FieldPolicyMode|string>,
 *     allowed_stage_ids?: ?list<string>
 * }
 * @phpstan-type FieldDescriptorSpec array{
 *     isMandatorySystemVisible?: bool,
 *     is_mandatory_system_visible?: bool,
 *     default_mode?: FieldPolicyMode|string
 * }
 */
final readonly class AntiEscalationPolicyGuard
{
    /** @var list<string> */
    public const array MANDATORY_SYSTEM_VISIBLE_FIELDS = [
        'id',
        'entity_type',
        'updated_at',
        'version',
    ];

    /**
     * Validates a role permission mutation against the actor's single active role.
     *
     * @param array<string, PermissionGrantSpec> $actorPermissions Actor's active role permission matrix keyed by permission_key
     * @param array<string, PermissionGrantSpec> $targetPermissions Target role's desired permission matrix keyed by permission_key
     * @param array<string, array<string, FieldDescriptorSpec>> $fieldCatalogByPermission Optional per-permission FLS field definitions
     * @param list<string> $mandatorySystemVisibleFields Additional mandatory-visible field names
     */
    public function assertCanMutateRole(
        string $actorActiveRoleId,
        string $targetRoleId,
        array $actorPermissions,
        array $targetPermissions,
        array $fieldCatalogByPermission = [],
        array $mandatorySystemVisibleFields = self::MANDATORY_SYSTEM_VISIBLE_FIELDS,
    ): void {
        if ($actorActiveRoleId === '' || $targetRoleId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.privilege_escalation_denied',
                detail: 'Actor active role and target role must be specified before role mutation.',
                context: [
                    'actor_active_role_id' => $actorActiveRoleId,
                    'target_role_id' => $targetRoleId,
                ],
            );
        }

        if (hash_equals($actorActiveRoleId, $targetRoleId)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.self_role_mutation_denied',
                detail: 'Actors cannot modify permissions of their own currently active role.',
                context: ['target_role_id' => $targetRoleId],
            );
        }

        $mandatoryLookup = array_fill_keys(
            array_values(array_unique([...self::MANDATORY_SYSTEM_VISIBLE_FIELDS, ...$mandatorySystemVisibleFields])),
            true,
        );

        foreach ($targetPermissions as $permissionKey => $targetGrant) {
            if (!PermissionKeyValidator::isValid($permissionKey) || str_starts_with($permissionKey, 'ai.')) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.privilege_escalation_denied',
                    detail: sprintf('Permission "%s" cannot be granted to custom roles.', $permissionKey),
                    context: ['permission_key' => $permissionKey],
                );
            }

            if (!array_key_exists($permissionKey, $actorPermissions)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.privilege_escalation_denied',
                    detail: sprintf('Actor active role does not hold permission "%s".', $permissionKey),
                    context: ['permission_key' => $permissionKey],
                );
            }

            $actorGrant = $actorPermissions[$permissionKey];
            $actorScope = self::resolveDataScope($actorGrant['data_scope']);
            $targetScope = self::resolveDataScope($targetGrant['data_scope']);

            if (!$actorScope->covers($targetScope)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.privilege_escalation_denied',
                    detail: sprintf(
                        'Actor data scope "%s" does not cover requested scope "%s" for permission "%s".',
                        $actorScope->value,
                        $targetScope->value,
                        $permissionKey,
                    ),
                    context: [
                        'permission_key' => $permissionKey,
                        'actor_scope' => $actorScope->value,
                        'target_scope' => $targetScope->value,
                    ],
                );
            }

            $this->assertStageScopeCovered(
                $permissionKey,
                $actorGrant['allowed_stage_ids'] ?? null,
                $targetGrant['allowed_stage_ids'] ?? null,
            );

            $this->assertFlsOverridesCovered(
                $permissionKey,
                $actorGrant['fls_overrides'] ?? [],
                $targetGrant['fls_overrides'] ?? [],
                $fieldCatalogByPermission[$permissionKey] ?? [],
                $mandatoryLookup,
            );
        }
    }

    /**
     * Checks whether an actor's DataScope covers a target DataScope under the incomparable Poset.
     */
    public function coversDataScope(DataScope $actorScope, DataScope $targetScope): bool
    {
        return $actorScope->covers($targetScope);
    }

    /**
     * Checks whether an actor's FieldPolicyMode covers a target FieldPolicyMode.
     */
    public function coversFieldMode(FieldPolicyMode $actorMode, FieldPolicyMode $targetMode): bool
    {
        return $actorMode->covers($targetMode);
    }

    /**
     * @param ?list<string> $actorStageIds
     * @param ?list<string> $targetStageIds
     */
    private function assertStageScopeCovered(string $permissionKey, ?array $actorStageIds, ?array $targetStageIds): void
    {
        if ($actorStageIds === null) {
            return;
        }

        if ($targetStageIds === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.privilege_escalation_denied',
                detail: sprintf('Cannot widen stage-scoped permission "%s" to unrestricted stages.', $permissionKey),
                context: ['permission_key' => $permissionKey],
            );
        }

        foreach ($targetStageIds as $stageId) {
            if (!in_array($stageId, $actorStageIds, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.privilege_escalation_denied',
                    detail: sprintf('Actor active role does not cover stage "%s" for permission "%s".', $stageId, $permissionKey),
                    context: ['permission_key' => $permissionKey, 'stage_id' => $stageId],
                );
            }
        }
    }

    /**
     * @param array<string, FieldPolicyMode|string> $actorOverrides
     * @param array<string, FieldPolicyMode|string> $targetOverrides
     * @param array<string, FieldDescriptorSpec> $fieldCatalog
     * @param array<string, true> $mandatoryLookup
     */
    private function assertFlsOverridesCovered(
        string $permissionKey,
        array $actorOverrides,
        array $targetOverrides,
        array $fieldCatalog,
        array $mandatoryLookup,
    ): void {
        $allFields = array_values(array_unique([
            ...array_keys($actorOverrides),
            ...array_keys($targetOverrides),
            ...array_keys($fieldCatalog),
        ]));

        foreach ($allFields as $fieldKey) {
            $descriptor = $fieldCatalog[$fieldKey] ?? [];
            $isMandatoryVisible = isset($mandatoryLookup[$fieldKey])
                || (bool) ($descriptor['isMandatorySystemVisible'] ?? $descriptor['is_mandatory_system_visible'] ?? false);

            $catalogDefault = isset($descriptor['default_mode'])
                ? self::resolveFieldPolicyMode($descriptor['default_mode'])
                : null;

            $targetMode = array_key_exists($fieldKey, $targetOverrides)
                ? self::resolveFieldPolicyMode($targetOverrides[$fieldKey])
                : ($catalogDefault ?? FieldPolicyMode::ReadWrite);

            if ($isMandatoryVisible && array_key_exists($fieldKey, $targetOverrides)
                && in_array($targetMode, [FieldPolicyMode::Hidden, FieldPolicyMode::Masked], true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'access.mandatory_field_visibility_violation',
                    detail: sprintf(
                        'Mandatory system-visible field "%s" cannot be set to "%s" on permission "%s".',
                        $fieldKey,
                        $targetMode->value,
                        $permissionKey,
                    ),
                    context: [
                        'permission_key' => $permissionKey,
                        'field' => $fieldKey,
                        'requested_mode' => $targetMode->value,
                    ],
                    violations: [
                        new FieldViolation(
                            pointer: '/permissions/'.$permissionKey.'/fls_overrides/'.$fieldKey,
                            code: 'mandatory_system_visible',
                            detail: sprintf('Field "%s" must remain ReadOnly or ReadWrite.', $fieldKey),
                        ),
                    ],
                );
            }

            $actorDefaultMode = $isMandatoryVisible
                ? ($catalogDefault ?? FieldPolicyMode::ReadOnly)
                : ($catalogDefault ?? FieldPolicyMode::Hidden);

            $actorMode = array_key_exists($fieldKey, $actorOverrides)
                ? self::resolveFieldPolicyMode($actorOverrides[$fieldKey])
                : $actorDefaultMode;

            if (!$actorMode->covers($targetMode)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.privilege_escalation_denied',
                    detail: sprintf(
                        'Actor FLS mode "%s" does not cover requested mode "%s" on field "%s" for permission "%s".',
                        $actorMode->value,
                        $targetMode->value,
                        $fieldKey,
                        $permissionKey,
                    ),
                    context: [
                        'permission_key' => $permissionKey,
                        'field' => $fieldKey,
                        'actor_mode' => $actorMode->value,
                        'target_mode' => $targetMode->value,
                    ],
                );
            }
        }
    }

    private static function resolveDataScope(DataScope|string $scope): DataScope
    {
        if ($scope instanceof DataScope) {
            return $scope;
        }

        $resolved = DataScope::tryFrom($scope);
        if ($resolved === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.invalid_data_scope',
                detail: sprintf('Unsupported data scope "%s".', $scope),
                context: ['data_scope' => $scope],
            );
        }

        return $resolved;
    }

    private static function resolveFieldPolicyMode(FieldPolicyMode|string $mode): FieldPolicyMode
    {
        if ($mode instanceof FieldPolicyMode) {
            return $mode;
        }

        $resolved = FieldPolicyMode::tryFrom($mode);
        if ($resolved === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.invalid_field_policy_mode',
                detail: sprintf('Unsupported field policy mode "%s".', $mode),
                context: ['field_policy_mode' => $mode],
            );
        }

        return $resolved;
    }
}
