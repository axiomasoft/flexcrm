<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use stdClass;

final class ActiveRoleSelectionPolicy
{
    /**
     * An existing invalidated binding is retained until an explicit selection, even when a
     * default is available. Multiple assignments to the same role count as one selection.
     *
     * @param list<object> $roles
     * @return array{role_inactive: bool, initial_role: ?string}
     */
    public static function selection(?object $session, array $roles): array
    {
        if ($session !== null) {
            $live = $session->invalidated_at === null && $session->unexpired;
            foreach ($roles as $role) {
                if ($live && $role->assignment_id === $session->assignment_id) {
                    return ['role_inactive' => false, 'initial_role' => null];
                }
            }

            return ['role_inactive' => true, 'initial_role' => null];
        }

        $distinct = [];
        foreach ($roles as $role) {
            if ($role->is_default) {
                return ['role_inactive' => false, 'initial_role' => $role->id];
            }
            $distinct[$role->id] = true;
        }
        if ($distinct === []) {
            throw AccessControlProblems::fromCode('no_active_role_in_company', 403);
        }
        if (count($distinct) > 1) {
            throw AccessControlProblems::fromCode('active_role_selection_required', 409);
        }

        return ['role_inactive' => false, 'initial_role' => array_key_first($distinct)];
    }

    /** @param list<object> $roles */
    public static function targetRole(array $roles, string $roleId): object
    {
        foreach ($roles as $role) {
            if ($role->id === $roleId) {
                return $role;
            }
        }

        throw AccessControlProblems::fromCode($roles === [] ? 'no_active_role_in_company' : 'role_inactive', 403);
    }

    public static function assertHoldingAllowed(bool $isHoldingRoot, stdClass $policy): void
    {
        if (!$isHoldingRoot && ($policy->features->{'org.holding_mode'} ?? null) !== true) {
            throw AccessControlProblems::fromCode('tariff_feature_disabled', 403);
        }
    }

    public static function assertFreshSnapshot(stdClass $policy): void
    {
        $now = time();
        if (strtotime($policy->issued_at) > $now || strtotime($policy->expires_at) <= $now) {
            throw AccessControlProblems::fromCode('entitlement_snapshot_stale', 503, retryable: true);
        }
    }

    public static function newTraceparent(): string
    {
        return '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01';
    }

    public static function capabilitiesHash(string $company, string $role, int $revision, int $policyEpoch): string
    {
        return hash('sha256', implode(':', [$company, $role, (string) $revision, (string) $policyEpoch]));
    }
}
