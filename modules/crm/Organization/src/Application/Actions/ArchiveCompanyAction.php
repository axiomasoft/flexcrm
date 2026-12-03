<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Organization\Application\Ports\CompanyRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;

final readonly class ArchiveCompanyAction
{
    public function __construct(
        private OrgTransaction $tx,
        private CompanyRepository $companies,
        private OrgOutbox $outbox,
        private UuidGenerator $uuids,
    ) {}

    public function execute(OrgActorContext $context, string $companyId): int
    {
        $id = OrgIdentifier::assertUuid($companyId, 'company_id');

        return $this->tx->run(function () use ($context, $id): int {
            if (!$this->tx->acquireAdvisoryXactLock(CreateCompanyAction::COMPANIES_LOCK_KEY)) {
                throw OrganizationProblems::concurrencyConflict('Concurrent company hierarchy mutation in progress.');
            }

            if (!$this->companies->softDelete($id)) {
                throw OrganizationProblems::nodeNotFound(sprintf('Active company "%s" not found.', $id));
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
