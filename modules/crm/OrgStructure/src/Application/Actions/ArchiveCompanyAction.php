<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\OrgStructure\Application\Ports\CompanyRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;

final readonly class ArchiveCompanyAction
{
    public function __construct(
        private OrgTransactionPort $tx,
        private CompanyRepositoryPort $companies,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
    ) {}

    public function execute(OrgActorContext $context, string $companyId): int
    {
        $id = OrgIdentifier::assertUuid($companyId, 'company_id');

        return $this->tx->run(function () use ($context, $id): int {
            if (!$this->tx->acquireAdvisoryXactLock(CreateCompanyAction::COMPANIES_LOCK_KEY)) {
                throw new OrgConcurrencyException('Concurrent company hierarchy mutation in progress.');
            }

            if (!$this->companies->softDelete($id)) {
                throw new OrgNotFoundException(sprintf('Active company "%s" not found.', $id));
            }
            $orgEpoch = $this->companies->currentOrgEpoch();
            $orderingSeq = max($orgEpoch, $this->companies->versionSequence($id));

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
            $this->outbox->publish($context, $event, $orderingSeq, $orgEpoch, $id);

            return $orgEpoch;
        });
    }
}
