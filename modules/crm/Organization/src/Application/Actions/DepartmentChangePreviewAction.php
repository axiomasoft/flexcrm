<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Organization\Application\DepartmentTreeService;
use FlexCrm\Modules\Organization\Application\Dtos\DepartmentChangePreviewInput;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentImpactChange;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\DepartmentImpact;
use FlexCrm\Modules\Organization\Contracts\PreparedDepartmentAdmission;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Domain\TreeMovePlanner;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\DepartmentChangePreviewRepository;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgDepartmentRepository;
use Illuminate\Contracts\Encryption\Encrypter;

final readonly class DepartmentChangePreviewAction
{
    public function __construct(
        private OrgTransaction $transaction,
        private DepartmentTreeService $tree,
        private DepartmentChangePreviewRepository $repository,
        private PgDepartmentRepository $departments,
        private TreeMovePlanner $moves,
        private JcsCanonicalizer $canonical,
        private Encrypter $encryption,
        private DepartmentImpact $impacts,
    ) {}

    public function execute(
        OrgActorContext $actor,
        AccessProof $proof,
        DepartmentChangePreviewInput $input,
        PreparedDepartmentAdmission $sourceAccess,
        ?PreparedDepartmentAdmission $targetAccess,
        array $descendantAccess = [],
        bool $closeMovesMembers = false,
    ): array {
        return $this->transaction->run(function () use ($actor, $proof, $input, $sourceAccess, $targetAccess, $descendantAccess, $closeMovesMembers): array {
            $this->tree->lockCompany($actor->companyId);
            $plan = $this->plan($actor, $proof, $input, $sourceAccess, $targetAccess, $descendantAccess, $closeMovesMembers);

            $visible = $sourceAccess->project(['impact' => $plan['impact']]);

            return [
                'previewRef' => $this->reference($proof, $plan),
                'expectedOrgEpoch' => $plan['epoch'],
                'impact' => (object) ($visible['impact'] ?? []),
            ];
        });
    }

    /** @return array{source: array, target: ?array, members: array, children: array, role: ?string, primary: ?bool, epoch: int, impact: array} */
    public function confirm(
        OrgActorContext $actor,
        AccessProof $proof,
        DepartmentChangePreviewInput $input,
        string $reference,
        int $epoch,
        PreparedDepartmentAdmission $sourceAccess,
        ?PreparedDepartmentAdmission $targetAccess,
        array $descendantAccess = [],
        bool $closeMovesMembers = false,
    ): array {
        $this->tree->lockCompany($actor->companyId);
        if ($epoch !== $this->departments->currentOrgEpoch()) {
            throw OrganizationProblems::fromCode('department_preview_changed', 409);
        }
        try {
            $plan = $this->plan($actor, $proof, $input, $sourceAccess, $targetAccess, $descendantAccess, $closeMovesMembers, locked: true);
        } catch (DomainProblem $error) {
            if ($error->httpStatus() === 404) {
                throw OrganizationProblems::fromCode('department_preview_changed', 409);
            }
            throw $error;
        }
        if (!hash_equals($this->reference($proof, $plan), $reference)) {
            throw OrganizationProblems::fromCode('department_preview_changed', 409);
        }

        return $plan;
    }

    private function plan(
        OrgActorContext $actor,
        AccessProof $proof,
        DepartmentChangePreviewInput $input,
        PreparedDepartmentAdmission $sourceAccess,
        ?PreparedDepartmentAdmission $targetAccess,
        array $descendantAccess,
        bool $closeMovesMembers,
        bool $locked = false,
    ): array {
        $company = $actor->companyId;
        $permission = $input->change === 'close' ? 'org.department.delete' : 'org.department.edit';
        if ($actor->companyMode !== 'scoped' || !$proof->allows($permission)) {
            throw OrganizationProblems::fromCode('ability_required', 403);
        }
        $epoch = $this->departments->currentOrgEpoch();
        if ($epoch !== $proof->orgEpoch()) {
            throw OrganizationProblems::fromCode('authorization_changed', 409, true);
        }
        $sourceAccess->revalidate();
        $targetAccess?->revalidate();
        $source = $this->repository->department($company, $input->departmentId, $locked);
        $sourceAccess->assertRow($this->repository->factsFor($source));
        if ($input->expectedVersion !== null && (int) $source['version'] !== $input->expectedVersion) {
            throw OrganizationProblems::fromCode('department_preview_changed', 409);
        }
        $targetId = match ($input->change) {
            'reassign' => $input->targetDepartmentId,
            'close' => $input->parentSpecified ? $input->parentId : $source['parent_id'],
            default => $input->parentSpecified ? $input->parentId : $source['parent_id'],
        };
        $target = $targetId === null ? null : $this->repository->department($company, $targetId, $locked);
        if ($target !== null) {
            if ($targetAccess === null) {
                throw OrganizationProblems::fromCode('department_preview_changed', 409);
            }
            $targetAccess->assertRow($this->repository->factsFor($target));
        }
        $subtree = $input->change === 'reassign' ? [$source] : $this->repository->subtree($company, $source['path'], $locked);
        if ($input->change !== 'reassign') {
            foreach ($subtree as $department) {
                if ($department['id'] === $source['id']) {
                    continue;
                }
                $access = $descendantAccess[$department['id']] ?? throw OrganizationProblems::fromCode('department_preview_changed', 409);
                $access->revalidate();
                $access->assertRow($this->repository->factsFor($department));
            }
        }
        $children = array_values(array_filter($subtree, static fn (array $node): bool => $node['parent_id'] === $source['id']));
        $memberDepartments = $input->change === 'reassign'
            ? [$source['id'], $targetId]
            : array_values(array_unique(array_filter([...array_column($subtree, 'id'), $targetId])));
        $members = $this->repository->memberships($company, $memberDepartments, $input->userId, $locked);
        $sourceMembers = array_values(array_filter($members, static fn (array $member): bool => $member['department_id'] === $source['id']));
        if ($input->change === 'close' && $closeMovesMembers !== ($sourceMembers !== [])) {
            throw OrganizationProblems::fromCode('department_preview_changed', 409);
        }
        $head = $input->headSpecified ? $input->headId : $source['head_user_id'];

        $rewrites = [];
        if ($input->change !== 'reassign') {
            try {
                $paths = array_map(static fn (array $node): array => ['id' => $node['id'], 'path' => $node['path']], $subtree);
                $treeMove = $this->moves->planMove($source['id'], $source['path'], $targetId, $target['path'] ?? null, $paths);
                $rewrites = $input->change === 'move' ? $treeMove['rewrites'] : $this->closingPaths($children, $paths, $target);
            } catch (DomainProblem $error) {
                if ($error->legacyV1Code() === 'cycle_detected') {
                    throw OrganizationProblems::fromCode('cycle_detected', 409);
                }
                throw $error;
            }
        }
        if ($input->change === 'reassign' && $sourceMembers === []) {
            throw OrganizationProblems::fromCode('resource_not_found', 404);
        }
        if ($input->change === 'close' && $target === null && $sourceMembers !== []) {
            throw OrganizationProblems::fromCode('replacement_department_required', 422);
        }
        if (($input->change === 'close' && ($target !== null || $children !== [])) && !$proof->allows('org.department.edit')) {
            throw OrganizationProblems::fromCode('ability_required', 403);
        }

        $movedUsers = $input->change === 'close' ? array_column($sourceMembers, 'user_id') : [];
        $responsible = array_values(array_unique(array_filter([$head, $target['head_user_id'] ?? null, $input->userId, ...$movedUsers])));
        $active = array_keys($this->repository->activeUsers($company, $responsible, $locked));
        if (array_diff($responsible, $active) !== []) {
            throw OrganizationProblems::fromCode('resource_not_found', 404);
        }

        $role = $input->memberRole ?? ($input->change === 'reassign' ? $sourceMembers[0]['role'] : null);
        $primary = $input->isPrimary ?? ($input->change === 'reassign' ? (bool) $sourceMembers[0]['is_primary'] : null);
        $affected = $input->change === 'reassign' ? [$input->userId] : array_values(array_unique(array_column(
            array_filter($members, static fn (array $row): bool => in_array($row['department_id'], array_column($subtree, 'id'), true)),
            'user_id',
        )));
        sort($affected, SORT_STRING);
        $beforeMemberships = $this->repository->currentMembershipsFor($company, $affected, $locked);
        $afterMemberships = $this->membershipDelta($input, $beforeMemberships, $targetId, $role, $primary);
        $departmentIds = array_values(array_unique(array_filter([
            ...array_column($subtree, 'id'), ...array_column($beforeMemberships, 'department_id'), $source['parent_id'], $targetId,
        ])));
        $beforeDepartments = $this->repository->currentDepartmentsFor($company, $departmentIds, $locked);
        $vacateHead = $input->change === 'reassign' && $source['head_user_id'] === $input->userId;
        $afterDepartments = [];
        foreach ($beforeDepartments as $department) {
            $id = $department['id'];
            if ($input->change === 'close' && $id === $source['id']) {
                continue;
            }
            $department['path'] = $rewrites[$id] ?? $department['path'];
            if ($id === $source['id']) {
                $department['head_user_id'] = $vacateHead ? null : $head;
            }
            $afterDepartments[] = $department;
        }

        $delta = new DepartmentImpactChange($company, $input->change, $epoch, $beforeDepartments,
            $afterDepartments, $beforeMemberships, $afterMemberships, $affected);
        $effects = $this->impacts->project($proof, $delta);
        $impact = [
            'departmentCount' => $input->change === 'reassign' ? 2 : count($subtree),
            'memberCount' => count($affected),
            'affectedProjectCount' => count($effects->projectIds),
            'affectedProjectIds' => $effects->projectIds,
            'unassignedTaskCount' => count($effects->unassignedTaskIds),
            'lostPermissions' => $effects->inheritedPermissions,
        ];

        return [
            'source' => $source, 'target' => $target, 'children' => $children, 'subtree' => $subtree,
            'members' => $members, 'sourceMembers' => $sourceMembers, 'role' => $role, 'primary' => $primary,
            'epoch' => $epoch, 'change' => $input->change, 'head' => $head, 'user' => $input->userId, 'impact' => $impact,
            'delta' => $delta, 'impactFingerprint' => $effects->fingerprint, 'vacateHead' => $vacateHead,
        ];
    }

    private function closingPaths(array $children, array $paths, ?array $parent): array
    {
        $rewrites = [];
        foreach ($children as $child) {
            $subtree = array_values(array_filter($paths, static fn (array $node): bool =>
                $node['path'] === $child['path'] || str_starts_with($node['path'], $child['path'].'.')));
            $plan = $this->moves->planMove($child['id'], $child['path'], $parent['id'] ?? null, $parent['path'] ?? null, $subtree);
            $rewrites += $plan['rewrites'];
        }

        return $rewrites;
    }

    private function membershipDelta(
        DepartmentChangePreviewInput $input,
        array $before,
        ?string $target,
        ?string $role,
        ?bool $primary,
    ): array {
        if ($input->change === 'move') {
            return $before;
        }
        $byUser = [];
        foreach ($before as $membership) {
            $byUser[$membership['user_id']][$membership['department_id']] = $membership;
        }
        $after = [];
        foreach ($byUser as $user => $departments) {
            $source = $departments[$input->departmentId] ?? null;
            if ($source !== null && ($input->change !== 'reassign' || $input->userId === $user)) {
                $destination = $departments[$target] ?? $source;
                unset($departments[$input->departmentId]);
                $departments[$target] = [
                    'department_id' => $target, 'user_id' => $user,
                    'role' => $role ?? $destination['role'],
                    'is_primary' => $primary ?? ($source['is_primary'] || $destination['is_primary']),
                ];
            }
            array_push($after, ...array_values($departments));
        }
        usort($after, static fn (array $left, array $right): int =>
            [$left['department_id'], $left['user_id']] <=> [$right['department_id'], $right['user_id']]);

        return $after;
    }

    private function reference(AccessProof $proof, array $plan): string
    {
        $binding = $this->transaction->scope();
        $scope = [
            $binding->incarnation, $binding->binding?->recoveryGeneration,
            $proof->accountId(), $proof->companyId(), $proof->actorId(), $proof->roleId(),
            $proof->principalType(), $proof->principalId(), $proof->sessionEpoch(), $proof->roleRevision(),
            $proof->accessEpoch(), $proof->policyEpoch(),
        ];

        $message = $this->canonical->canonicalize(json_encode([$scope, $plan], JSON_THROW_ON_ERROR));
        $key = hash_hmac('sha256', 'org.department.change-preview.v1', $this->encryption->getKey(), true);

        return hash_hmac('sha256', $message, $key);
    }
}
