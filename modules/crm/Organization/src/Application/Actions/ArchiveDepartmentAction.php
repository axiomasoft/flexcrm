<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Kernel\Entitlements\PreparedEntityCap;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Organization\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;

final readonly class ArchiveDepartmentAction
{
    public function __construct(
        private OrgTransactionPort $tx,
        private DepartmentRepositoryPort $departments,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
        private ?LocalEntityCapPort $quotas = null,
    ) {}

    public function execute(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
        ?PreparedEntityCap $preparedQuota = null,
    ): int {
        $cid = OrgIdentifier::assertUuid($companyId, 'company_id');
        $id = OrgIdentifier::assertUuid($departmentId, 'department_id');

        $quota = $preparedQuota;
        if ($quota === null && $this->quotas !== null && !$this->tx->isActive()) {
            $quota = $this->quotas->prepare($context->accountId, 'org.department.delete', 'org.departments.max');
        }

        return $this->tx->run(function () use ($context, $cid, $id, $quota): int {
            if (!$this->tx->acquireAdvisoryXactLock(CreateDepartmentAction::lockKey($cid))) {
                throw new OrgConcurrencyException('Concurrent department hierarchy mutation in progress.');
            }

            if ($quota !== null) {
                if ($this->departments->findById($cid, $id) === null) {
                    throw new OrgNotFoundException(sprintf('Active department "%s" not found.', $id));
                }
                // Decrement before soft-delete so uninitialized counters seed from active rows without underflow.
                $quota->assertAndIncrement($cid, 'org.departments.max', -1);
            }

            if (!$this->departments->softDelete($cid, $id)) {
                throw new OrgNotFoundException(sprintf('Active department "%s" not found.', $id));
            }
            $orgEpoch = $this->departments->currentOrgEpoch();

            $event = new OrgDomainEvent(
                eventId: $this->uuids->nextUuidV7(),
                eventType: 'org.department.archived',
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                orderingKey: 'org:department:'.$id,
                payload: [
                    'company_id' => $cid,
                    'department_id' => $id,
                    'org_epoch' => $orgEpoch,
                ],
            );
            $this->outbox->publish($context, $event, $orgEpoch, $orgEpoch, $cid);

            return $orgEpoch;
        });
    }
}
