<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Services;

use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectDepartmentBinding;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectEntityLink;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use FlexCrm\Modules\Projects\Domain\ValueObjects\ProjectPrincipalUrn;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Evaluates 7-contour project workspace access (`ADR-N16`, `domains/03` §5.1):
 * Identity ∩ AccountTariff ∩ UserAppSeat ∩ OrgMembership ∩ ActiveRolePolicy ∩ ProjectRoleGrant ∩ FLS
 * plus strict `external_guest` (`assigned_or_followed_only` + `expose_summary_to_guests`) isolation.
 */
final readonly class ProjectAccessEvaluator
{
    private const array ROLE_RANK = [
        'project_owner' => 40,
        'project_moderator' => 30,
        'project_member' => 20,
        'external_guest' => 10,
    ];

    /**
     * @param list<ProjectDepartmentBinding> $departmentBindings
     * @return array{allowed: bool, effectiveRole: ?string, reason: string, principalUrns: list<string>}
     */
    #[\NoDiscard]
    public function evaluateProjectAccess(
        Project $project,
        OperationContext $ctx,
        ?ProjectMember $directMember,
        array $departmentBindings = [],
        bool $activeRoleAllows = true,
        ?string $requiredTariffSlot = 'plan:base',
    ): array {
        return $this->evaluateForDepartment(
            $project, $ctx->actorUserId->value, $ctx->visibleCompanyIds, $ctx->licensedAppSlots,
            $ctx->orgScopeLtree, $directMember, $departmentBindings, $activeRoleAllows, $requiredTariffSlot,
        );
    }

    /**
     * Evaluate the owner facts for one proven role and one department path.
     * No employee operation context or session is constructed for previews.
     *
     * @param list<string> $visibleCompanyIds
     * @param list<string> $licensedAppSlots
     * @param list<ProjectDepartmentBinding> $departmentBindings
     * @return array{allowed: bool, effectiveRole: ?string, reason: string, principalUrns: list<string>}
     */
    #[\NoDiscard]
    public function evaluateForDepartment(
        Project $project,
        string $actorId,
        array $visibleCompanyIds,
        array $licensedAppSlots,
        ?string $departmentPath,
        ?ProjectMember $directMember,
        array $departmentBindings,
        bool $activeRoleAllows,
        ?string $requiredTariffSlot = 'plan:base',
    ): array {
        if ($actorId === '') {
            return ['allowed' => false, 'effectiveRole' => null, 'reason' => 'identity_missing', 'principalUrns' => []];
        }

        if ($requiredTariffSlot !== null && ! in_array($requiredTariffSlot, $licensedAppSlots, true)) {
            return ['allowed' => false, 'effectiveRole' => null, 'reason' => 'tariff_slot_missing', 'principalUrns' => []];
        }

        if ($directMember !== null && ($directMember->userId !== $actorId
            || $directMember->projectId !== $project->id || $directMember->companyId !== $project->companyId)) {
            return ['allowed' => false, 'effectiveRole' => null, 'reason' => 'project_member_mismatch', 'principalUrns' => []];
        }

        if ($directMember?->requiredAppSeat !== null && ! in_array($directMember->requiredAppSeat, $licensedAppSlots, true)) {
            return ['allowed' => false, 'effectiveRole' => null, 'reason' => 'app_seat_missing', 'principalUrns' => []];
        }

        if (! in_array($project->companyId, $visibleCompanyIds, true)) {
            return ['allowed' => false, 'effectiveRole' => null, 'reason' => 'org_company_invisible', 'principalUrns' => []];
        }

        if (! $activeRoleAllows) {
            return ['allowed' => false, 'effectiveRole' => null, 'reason' => 'active_role_denied', 'principalUrns' => []];
        }

        $effectiveRole = null;
        $principalUrns = [];

        if ($project->ownerUserId === $actorId) {
            $effectiveRole = 'project_owner';
            $principalUrns[] = ProjectPrincipalUrn::forProjectRole($project->id, 'project_owner')->value;
        }

        if ($directMember !== null) {
            $effectiveRole = $this->strongestRole($effectiveRole, $directMember->projectRole);
            $principalUrns[] = $directMember->principalUrn()->value;
        }

        foreach ($departmentBindings as $binding) {
            if ($binding->projectId !== $project->id || $binding->companyId !== $project->companyId) {
                return ['allowed' => false, 'effectiveRole' => null, 'reason' => 'project_department_mismatch', 'principalUrns' => []];
            }
            if ($binding->matchesActorDepartment($departmentPath)) {
                $effectiveRole = $this->strongestRole($effectiveRole, $binding->defaultProjectRole);
                $principalUrns[] = $binding->departmentUrn()->value;
                $principalUrns[] = ProjectPrincipalUrn::forProjectRole($project->id, $binding->defaultProjectRole)->value;
            }
        }

        if ($effectiveRole === null && in_array($project->visibility, ['internal_company', 'public_portal'], true)) {
            $effectiveRole = $project->visibility === 'internal_company' ? 'project_member' : 'external_guest';
        }

        if ($effectiveRole === null) {
            return ['allowed' => false, 'effectiveRole' => null, 'reason' => 'project_grant_missing', 'principalUrns' => []];
        }

        $principalUrns = array_values(array_unique($principalUrns));
        sort($principalUrns, SORT_STRING);

        return [
            'allowed' => true,
            'effectiveRole' => $effectiveRole,
            'reason' => 'granted',
            'principalUrns' => $principalUrns,
        ];
    }

    #[\NoDiscard]
    public function canViewEntityLink(
        ProjectEntityLink $link,
        ?ProjectMember $member,
        ?string $effectiveRole,
        bool $isAssignedOrFollowed = false,
    ): bool {
        if (!in_array($effectiveRole, ProjectMember::ALLOWED_ROLES, true)
            || ($member !== null && ($member->projectId !== $link->projectId || $member->companyId !== $link->companyId))) {
            return false;
        }

        $isGuest = $effectiveRole === 'external_guest' || ($member !== null && $member->isExternalGuest());
        if (! $isGuest) {
            return true;
        }

        if (! $link->exposeSummaryToGuests) {
            return false;
        }

        $guestScope = $member?->guestScope ?? 'assigned_or_followed_only';
        if ($guestScope === 'assigned_or_followed_only' && ! $isAssignedOrFollowed) {
            return false;
        }

        return true;
    }

    /**
     * @param list<ProjectEntityLink> $links
     * @param list<string> $assignedOrFollowedEntityKeys `<entityType>:<lowercaseEntityId>` keys
     * @return list<ProjectEntityLink>
     */
    #[\NoDiscard]
    public function filterVisibleEntityLinks(
        array $links,
        ?ProjectMember $member,
        ?string $effectiveRole,
        Project $project,
        array $assignedOrFollowedEntityKeys = [],
    ): array {
        $assignedMap = array_fill_keys(
            array_map(static fn (string $k): string => strtolower(trim($k)), $assignedOrFollowedEntityKeys),
            true,
        );

        $visible = [];
        foreach ($links as $link) {
            if ($link->projectId !== $project->id || $link->companyId !== $project->companyId) {
                continue;
            }
            $isAssigned = isset($assignedMap[$link->entityKey()]);
            if ($this->canViewEntityLink($link, $member, $effectiveRole, $isAssigned)) {
                $visible[] = $link;
            }
        }

        return $visible;
    }

    private function strongestRole(?string $current, string $candidate): string
    {
        if ($current === null) {
            return $candidate;
        }

        $currRank = self::ROLE_RANK[$current] ?? 0;
        $candRank = self::ROLE_RANK[$candidate] ?? 0;

        return $candRank > $currRank ? $candidate : $current;
    }
}
