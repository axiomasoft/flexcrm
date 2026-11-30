<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\OrgStructure\Application\Ports\CompanyRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\CompanyTreeServiceInterface;
use FlexCrm\Modules\OrgStructure\Contracts\Data\CompanyNode;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Data\TreeMoveResult;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Domain\CompanyKind;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use FlexCrm\Modules\OrgStructure\Domain\RussianCompanyRequisites;
use FlexCrm\Modules\OrgStructure\Domain\TreeMovePlanner;
use ValueError;

final readonly class CompanyTreeService implements CompanyTreeServiceInterface
{
    private const string COMPANIES_LOCK_KEY = 'flexcrm:org_tree:companies';

    public function __construct(
        private OrgTransactionPort $tx,
        private CompanyRepositoryPort $companies,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
        private TreeMovePlanner $planner = new TreeMovePlanner(),
    ) {}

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
        $trimmedName = trim($name);
        if ($trimmedName === '') {
            throw new OrgValidationException('Company name must be non-empty.');
        }

        try {
            $companyKind = CompanyKind::from($kind);
        } catch (ValueError $e) {
            throw new OrgValidationException(sprintf('Invalid company kind "%s".', $kind), previous: $e);
        }

        if ($isHoldingRoot && ($parentCompanyId !== null || $companyKind !== CompanyKind::HoldingRoot)) {
            throw new OrgValidationException('Holding root company cannot have a parent and must have kind holding_root.');
        }

        $requisites = new RussianCompanyRequisites($inn, $kpp, $ogrn);
        $id = $companyId !== null
            ? OrgIdentifier::assertUuid($companyId, 'company_id')
            : $this->uuids->nextUuidV7();
        $parentId = $parentCompanyId !== null
            ? OrgIdentifier::assertUuid($parentCompanyId, 'parent_company_id')
            : null;
        $label = OrgIdentifier::companyLabel($id);

        return $this->tx->run(function () use (
            $context,
            $id,
            $parentId,
            $label,
            $companyKind,
            $trimmedName,
            $shortName,
            $requisites,
            $isHoldingRoot,
            $isPrimary,
            $capacityAllocationRef,
        ): CompanyNode {
            if (!$this->tx->acquireAdvisoryXactLock(self::COMPANIES_LOCK_KEY)) {
                throw new OrgConcurrencyException('Concurrent company hierarchy mutation in progress.');
            }

            $parentPath = null;
            if ($parentId !== null) {
                $parent = $this->companies->findById($parentId);
                if ($parent === null) {
                    throw new OrgNotFoundException(sprintf('Parent company "%s" not found.', $parentId));
                }
                $parentPath = $parent->path;
            }

            $path = $this->planner->childPath($parentPath, $label);
            $node = new CompanyNode(
                id: $id,
                parentCompanyId: $parentId,
                label: $label,
                path: $path,
                kind: $companyKind->value,
                name: $trimmedName,
                shortName: $shortName,
                inn: $requisites->inn,
                kpp: $requisites->kpp,
                ogrn: $requisites->ogrn,
                isHoldingRoot: $isHoldingRoot,
                isPrimary: $isPrimary,
                quotaFreezeStatus: 'active',
                capacityAllocationRef: $capacityAllocationRef,
            );

            $this->companies->insert($node);
            $orgEpoch = $this->companies->currentOrgEpoch();

            $event = new OrgDomainEvent(
                eventId: $this->uuids->nextUuidV7(),
                eventType: 'org.company.created',
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                orderingKey: 'org:company:'.$id,
                payload: [
                    'company_id' => $id,
                    'parent_company_id' => $parentId,
                    'kind' => $companyKind->value,
                    'path' => $path,
                    'org_epoch' => $orgEpoch,
                ],
            );
            $this->outbox->publish($context, $event, $orgEpoch, $orgEpoch, $id);

            return $node;
        });
    }

    public function moveSubtree(
        OrgActorContext $context,
        string $companyId,
        ?string $newParentCompanyId,
    ): TreeMoveResult {
        $id = OrgIdentifier::assertUuid($companyId, 'company_id');
        $targetParentId = $newParentCompanyId !== null
            ? OrgIdentifier::assertUuid($newParentCompanyId, 'new_parent_company_id')
            : null;

        return $this->tx->run(function () use ($context, $id, $targetParentId): TreeMoveResult {
            if (!$this->tx->acquireAdvisoryXactLock(self::COMPANIES_LOCK_KEY)) {
                throw new OrgConcurrencyException('Concurrent company hierarchy mutation in progress.');
            }

            $moving = $this->companies->findById($id);
            if ($moving === null) {
                throw new OrgNotFoundException(sprintf('Company "%s" not found.', $id));
            }
            if ($moving->isHoldingRoot && $targetParentId !== null) {
                throw new OrgValidationException('Holding root cannot be moved beneath another company.');
            }

            $newParentPath = null;
            if ($targetParentId !== null) {
                $targetParent = $this->companies->findById($targetParentId);
                if ($targetParent === null) {
                    throw new OrgNotFoundException(sprintf('Target parent company "%s" not found.', $targetParentId));
                }
                $newParentPath = $targetParent->path;
            }

            if ($moving->parentCompanyId === $targetParentId) {
                return new TreeMoveResult($id, $moving->path, $moving->path, 0, $this->companies->currentOrgEpoch());
            }

            $subtreeNodes = array_map(
                static fn (CompanyNode $node): array => ['id' => $node->id, 'path' => $node->path],
                $this->companies->findSubtree($moving->path),
            );
            $plan = $this->planner->planMove($id, $moving->path, $targetParentId, $newParentPath, $subtreeNodes);

            $rewritten = $this->companies->updatePaths($id, $targetParentId, $plan['rewrites']);
            if ($rewritten !== count($plan['rewrites'])) {
                throw new OrgValidationException('The current scope cannot update the complete company subtree.');
            }
            $orgEpoch = $this->companies->currentOrgEpoch();

            $event = new OrgDomainEvent(
                eventId: $this->uuids->nextUuidV7(),
                eventType: 'org.company.updated',
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                orderingKey: 'org:company:'.$id,
                payload: [
                    'company_id' => $id,
                    'parent_company_id' => $targetParentId,
                    'old_path' => $moving->path,
                    'new_path' => $plan['newRootPath'],
                    'org_epoch' => $orgEpoch,
                ],
            );
            $this->outbox->publish($context, $event, $orgEpoch, $orgEpoch, $id);

            return new TreeMoveResult(
                nodeId: $id,
                oldPath: $moving->path,
                newPath: $plan['newRootPath'],
                rewrittenCount: $rewritten,
                orgEpoch: $orgEpoch,
            );
        });
    }

    public function archiveCompany(OrgActorContext $context, string $companyId): int
    {
        $id = OrgIdentifier::assertUuid($companyId, 'company_id');

        return $this->tx->run(function () use ($context, $id): int {
            if (!$this->tx->acquireAdvisoryXactLock(self::COMPANIES_LOCK_KEY)) {
                throw new OrgConcurrencyException('Concurrent company hierarchy mutation in progress.');
            }

            if (!$this->companies->softDelete($id)) {
                throw new OrgNotFoundException(sprintf('Active company "%s" not found.', $id));
            }
            $orgEpoch = $this->companies->currentOrgEpoch();

            $event = new OrgDomainEvent(
                eventId: $this->uuids->nextUuidV7(),
                eventType: 'org.company.archived',
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                orderingKey: 'org:company:'.$id,
                payload: [
                    'company_id' => $id,
                    'org_epoch' => $orgEpoch,
                ],
            );
            $this->outbox->publish($context, $event, $orgEpoch, $orgEpoch, $id);

            return $orgEpoch;
        });
    }
}
