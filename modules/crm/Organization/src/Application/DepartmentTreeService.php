<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application;

use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Kernel\Entitlements\PreparedEntityCap;
use FlexCrm\Modules\Organization\Application\Actions\ArchiveDepartmentAction;
use FlexCrm\Modules\Organization\Application\Actions\AssignDepartmentMemberAction;
use FlexCrm\Modules\Organization\Application\Actions\CreateDepartmentAction;
use FlexCrm\Modules\Organization\Application\Actions\MoveDepartmentSubtreeAction;
use FlexCrm\Modules\Organization\Application\Actions\RemoveDepartmentMemberAction;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentMemberRepository;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentMemberRecord;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentNode;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Data\TreeMoveResult;
use FlexCrm\Modules\Organization\Contracts\DepartmentTreeService as DepartmentTreeServiceApi;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Domain\TreeMovePlanner;

final readonly class DepartmentTreeService implements DepartmentTreeServiceApi
{
    private CreateDepartmentAction $create;
    private MoveDepartmentSubtreeAction $move;
    private ArchiveDepartmentAction $archive;
    private AssignDepartmentMemberAction $assignMember;
    private RemoveDepartmentMemberAction $removeMember;

    public function __construct(
        private OrgTransaction $tx,
        DepartmentRepository $departments,
        DepartmentMemberRepository $members,
        OrgOutbox $outbox,
        UuidGenerator $uuids,
        TreeMovePlanner $planner = new TreeMovePlanner(),
        ?LocalEntityCapPort $quotas = null,
    ) {
        $this->create = new CreateDepartmentAction($tx, $departments, $outbox, $uuids, $planner);
        $this->move = new MoveDepartmentSubtreeAction($tx, $departments, $outbox, $uuids, $planner);
        $this->archive = new ArchiveDepartmentAction($tx, $departments, $outbox, $uuids, $quotas);
        $this->assignMember = new AssignDepartmentMemberAction($tx, $members, $outbox, $uuids);
        $this->removeMember = new RemoveDepartmentMemberAction($tx, $members, $outbox, $uuids);
    }

    public function createDepartment(
        OrgActorContext $context,
        string $companyId,
        string $name,
        ?string $parentId = null,
        ?string $code = null,
        ?string $headUserId = null,
        int $sortOrder = 0,
        ?string $departmentId = null,
    ): DepartmentNode {
        return $this->create->execute($context, $companyId, $name, $parentId, $code, $headUserId, $sortOrder, $departmentId);
    }

    public function moveSubtree(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
        ?string $newParentId,
    ): TreeMoveResult {
        return $this->move->execute($context, $companyId, $departmentId, $newParentId);
    }

    public function archiveDepartment(OrgActorContext $context, string $companyId, string $departmentId, ?PreparedEntityCap $quota = null): int
    {
        return $this->archive->execute($context, $companyId, $departmentId, $quota);
    }

    public function assignMember(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
        string $userId,
        string $role = 'member',
        bool $isPrimary = false,
        bool $addOnly = false,
    ): DepartmentMemberRecord {
        return $this->tx->run(function () use ($context, $companyId, $departmentId, $userId, $role, $isPrimary, $addOnly): DepartmentMemberRecord {
            $this->lockCompany($companyId);

            return $this->assignMember->execute($context, $companyId, $departmentId, $userId, $role, $isPrimary, $addOnly);
        });
    }

    public function removeMember(OrgActorContext $context, string $companyId, string $departmentId, string $userId): void
    {
        $this->tx->run(function () use ($context, $companyId, $departmentId, $userId): void {
            $this->lockCompany($companyId);
            $this->removeMember->execute($context, $companyId, $departmentId, $userId);
        });
    }

    public function lockCompany(string $companyId): void
    {
        if (!$this->tx->acquireAdvisoryXactLock(CreateDepartmentAction::lockKey($companyId))) {
            throw OrganizationProblems::concurrencyConflict();
        }
    }
}
