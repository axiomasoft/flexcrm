<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Services;

use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyMode;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Domain\DataScope;
use FlexCrm\Modules\AccessControl\Domain\PermissionKeyValidator;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;

final class RoleAntiEscalationGuard
{
    public static function guard(PreparedAuthorization $auth, string $operation, array $state, array $licensed): void
    {
        [$target, $actor] = [$state['target'], $state['actor']];
        if (in_array($operation, ['permissions', 'archive'], true)) {
            self::assertMutable((bool) $target->is_system, $target->id === $auth->activeRoleId, $operation === 'permissions');
        }
        if (in_array($operation, ['permissions', 'archive', 'grant', 'revoke'], true)) {
            self::assertHierarchy((int) $actor->hierarchy_rank, (int) $target->hierarchy_rank);
        }
        if (in_array($operation, ['clone', 'permissions', 'grant'], true)) {
            self::assertCeilings($actor->scope_ceiling, $state['ceiling'], $state['actor_matrix'], $state['matrix'], $licensed);
        }
    }

    public static function assertMutable(bool $system, bool $active, bool $editing): void
    {
        if ($active && $editing) {
            self::deny('role_self_escalation_forbidden');
        }
        if ($system) {
            self::deny('system_role_immutable');
        }
    }

    public static function assertHierarchy(int $actorRank, int $targetRank): void
    {
        if ($targetRank < $actorRank) {
            self::deny('hierarchy_rank_escalation_forbidden');
        }
    }

    public static function assertCeilings(string $actorCeiling, string $targetCeiling, array $actor, array $target, array $licensed): void
    {
        $scope = DataScope::from($targetCeiling)->rank();
        if ($scope > DataScope::from($actorCeiling)->rank()) {
            self::deny('scope_ceiling_exceeded');
        }
        foreach ($target as $key => $grant) {
            if (!PermissionKeyValidator::isValid($key)) {
                throw new HttpProblemException('validation_failed', 422);
            }
            $rank = DataScope::from($grant['data_scope'])->rank();
            if ($rank > $scope) {
                self::deny('scope_ceiling_exceeded');
            }
            if ($grant['effect'] === 'deny') {
                continue;
            }
            $boundary = $actor[$key] ?? null;
            if (!isset($licensed[$key]) || $boundary === null || $boundary['effect'] !== 'allow') {
                self::deny('permission_ceiling_exceeded');
            }
            if ($rank > DataScope::from($boundary['data_scope'])->rank()
                || ($boundary['stage_scope'] !== [] && $grant['stage_scope'] != $boundary['stage_scope'])
                || ($boundary['condition'] !== [] && $grant['condition'] != $boundary['condition'])) {
                self::deny('scope_ceiling_exceeded');
            }
            self::assertFields($boundary['field_policy'], $grant['field_policy']);
        }
    }

    private static function assertFields(array $actor, array $target): void
    {
        // A change to globs cannot be proven narrower by comparing a finite set of named paths.
        if (($actor['patterns'] ?? []) !== ($target['patterns'] ?? [])
            || FieldPolicyMode::from($target['default_mode'] ?? 'hidden')->rank()
                > FieldPolicyMode::from($actor['default_mode'] ?? 'hidden')->rank()
            || array_diff($actor['explicit_deny'] ?? [], $target['explicit_deny'] ?? []) !== []) {
            self::deny('field_policy_ceiling_exceeded');
        }
        $paths = array_values(array_unique([...array_keys($actor['fields'] ?? []), ...array_keys($target['fields'] ?? [])]));
        $left = ResolvedFieldPolicy::resolve($paths, $actor);
        $right = ResolvedFieldPolicy::resolve($paths, $target);
        foreach ($right->rules as $path => $rule) {
            if (ResolvedFieldPolicy::intersectRules($left->rules[$path], $rule) != $rule) {
                self::deny('field_policy_ceiling_exceeded');
            }
        }
    }

    private static function deny(string $code): never
    {
        throw new HttpProblemException($code, 403);
    }
}
