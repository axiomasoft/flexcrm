<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentMemberRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\DepartmentMemberRecord;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Domain\DepartmentMemberRole;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use ValueError;

final readonly class AssignDepartmentMemberAction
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
        string $role = 'member',
        bool $isPrimary = false,
    ): DepartmentMemberRecord {
        $cid = OrgIdentifier::assertUuid($companyId, 'company_id');
        $did = OrgIdentifier::assertUuid($departmentId, 'department_id');
        $uid = OrgIdentifier::assertUuid($userId, 'user_id');

        try {
            $memberRole = DepartmentMemberRole::from($role);
        } catch (ValueError $e) {
            throw new OrgValidationException(sprintf('Invalid department member role "%s".', $role), previous: $e);
        }

        $memberId = $this->uuids->nextUuidV7();

        return $this->tx->run(function () use ($context, $memberId, $cid, $did, $uid, $memberRole, $isPrimary): DepartmentMemberRecord {
            $outcome = $this->members->upsertMember($memberId, $cid, $did, $uid, $memberRole->value, $isPrimary);

            if ($outcome['created'] || $outcome['previousRole'] !== $memberRole->value) {
                $eventType = $outcome['created']
                    ? 'org.department_member.added'
                    : 'org.department_member.role_changed';
                $event = new OrgDomainEvent(
                    eventId: $this->uuids->nextUuidV7(),
                    eventType: $eventType,
                    occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                    orderingKey: 'org:department_member:'.$cid.':'.$uid,
                    payload: [
                        'company_id' => $cid,
                        'department_id' => $did,
                        'user_id' => $uid,
                        'role' => $memberRole->value,
                        'is_primary' => $isPrimary,
                    ],
                );
                $sequence = $this->members->nextEventSequence($cid, $uid);
                $this->outbox->publish($context, $event, $sequence, $sequence, $cid);
            }

            return $outcome['record'];
        });
    }
}
