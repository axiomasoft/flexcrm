<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Organization\Application\Ports\CompanyRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Organization\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\Organization\Contracts\Data\CompanyNode;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\Organization\Domain\CompanyKind;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Domain\RussianCompanyRequisites;
use FlexCrm\Modules\Organization\Domain\TreeMovePlanner;
use ValueError;

final readonly class CreateCompanyAction
{
    public const string COMPANIES_LOCK_KEY = 'flexcrm:org_tree:companies';

    public function __construct(
        private OrgTransactionPort $tx,
        private CompanyRepositoryPort $companies,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
        private TreeMovePlanner $planner = new TreeMovePlanner(),
    ) {}

    public function execute(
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
        $id = $companyId !== null ? OrgIdentifier::assertUuid($companyId, 'company_id') : $this->uuids->nextUuidV7();
        $parentId = $parentCompanyId !== null ? OrgIdentifier::assertUuid($parentCompanyId, 'parent_company_id') : null;
        $label = OrgIdentifier::companyLabel($id);

        return $this->tx->run(function () use (
            $context, $id, $parentId, $label, $companyKind, $trimmedName,
            $shortName, $requisites, $isHoldingRoot, $isPrimary, $capacityAllocationRef,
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
                id: $id, parentCompanyId: $parentId, label: $label, path: $path,
                kind: $companyKind->value, name: $trimmedName, shortName: $shortName,
                inn: $requisites->inn, kpp: $requisites->kpp, ogrn: $requisites->ogrn,
                isHoldingRoot: $isHoldingRoot, isPrimary: $isPrimary,
                quotaFreezeStatus: 'active', capacityAllocationRef: $capacityAllocationRef,
            );

            $this->companies->insert($node);
            $orgEpoch = $this->companies->currentOrgEpoch();
            $orderingSeq = max($orgEpoch, $this->companies->versionSequence($id));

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
            $this->outbox->publish($context, $event, $orderingSeq, $orgEpoch, $id);

            return $node;
        });
    }
}
