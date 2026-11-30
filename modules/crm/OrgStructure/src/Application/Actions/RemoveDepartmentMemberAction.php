<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentMemberRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;

final readonly class RemoveDepartmentMemberAction
{
    public function __construct(
        private OrgTransactionPort $tx,
        private DepartmentMemberRepositoryPort $members,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
    ) {}

    public function execute(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
        string $userId,
    ): void {
        $cid = OrgIdentifier::assertUuid($companyId, 'company_id');
        $did = OrgIdentifier::assertUuid($departmentId, 'department_id');
        $uid = OrgIdentifier::assertUuid($userId, 'user_id');

        $this->tx->run(function () use ($context, $cid, $did, $uid): void {
            if (!$this->members->deleteMember($cid, $did, $uid)) {
                throw new OrgNotFoundException('Department membership record not found.');
            }

            $event = new OrgDomainEvent(
                eventId: $this->uuids->nextUuidV7(),
                eventType: 'org.department_member.removed',
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                orderingKey: 'org:department_member:'.$cid.':'.$uid,
                payload: [
                    'company_id' => $cid,
                    'department_id' => $did,
                    'user_id' => $uid,
                ],
            );
            $sequence = $this->members->nextEventSequence($cid, $uid);
            $this->outbox->publish($context, $event, $sequence, $sequence, $cid);
        });
    }
}
