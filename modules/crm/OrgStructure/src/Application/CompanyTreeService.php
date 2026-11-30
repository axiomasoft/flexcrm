<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use FlexCrm\Modules\OrgStructure\Application\Actions\ArchiveCompanyAction;
use FlexCrm\Modules\OrgStructure\Application\Actions\CreateCompanyAction;
use FlexCrm\Modules\OrgStructure\Application\Actions\MoveCompanySubtreeAction;
use FlexCrm\Modules\OrgStructure\Application\Actions\UpdateCompanyAction;
use FlexCrm\Modules\OrgStructure\Application\Ports\CompanyRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\CompanyTreeServiceInterface;
use FlexCrm\Modules\OrgStructure\Contracts\Data\CompanyNode;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Data\TreeMoveResult;
use FlexCrm\Modules\OrgStructure\Domain\TreeMovePlanner;

final readonly class CompanyTreeService implements CompanyTreeServiceInterface
{
    private CreateCompanyAction $create;
    private MoveCompanySubtreeAction $move;
    private UpdateCompanyAction $update;
    private ArchiveCompanyAction $archive;

    public function __construct(
        OrgTransactionPort $tx,
        CompanyRepositoryPort $companies,
        OrgOutboxPort $outbox,
        UuidGeneratorPort $uuids,
        TreeMovePlanner $planner = new TreeMovePlanner(),
    ) {
        $this->create = new CreateCompanyAction($tx, $companies, $outbox, $uuids, $planner);
        $this->move = new MoveCompanySubtreeAction($tx, $companies, $outbox, $uuids, $planner);
        $this->update = new UpdateCompanyAction($tx, $companies, $this->move, $outbox, $uuids);
        $this->archive = new ArchiveCompanyAction($tx, $companies, $outbox, $uuids);
    }

    public function createCompany(
        OrgActorContext $context,
        string $name,
        string $kind,
        ?string $parentCompanyId = null,
        ?string $shortName = null,
        ?string $inn = null,
        ?string $kpp = null,
        ?string $ogrn = null,
        bool $isHoldingRoot = false,
        bool $isPrimary = false,
        ?string $companyId = null,
        ?string $capacityAllocationRef = null,
    ): CompanyNode {
        return $this->create->execute(
            $context, $name, $kind, $parentCompanyId, $shortName, $inn, $kpp, $ogrn,
            $isHoldingRoot, $isPrimary, $companyId, $capacityAllocationRef,
        );
    }

    /** @param array<string, mixed> $data */
    public function updateCompany(OrgActorContext $context, string $companyId, array $data): void
    {
        $this->update->execute($context, $companyId, $data);
    }

    public function moveSubtree(
        OrgActorContext $context,
        string $companyId,
        ?string $newParentCompanyId,
    ): TreeMoveResult {
        return $this->move->execute($context, $companyId, $newParentCompanyId);
    }

    public function archiveCompany(OrgActorContext $context, string $companyId): int
    {
        return $this->archive->execute($context, $companyId);
    }
}
