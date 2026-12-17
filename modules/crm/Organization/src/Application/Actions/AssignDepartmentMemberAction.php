<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentMemberRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentMemberRecord;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Domain\DepartmentMemberRole;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use ValueError;

final readonly class AssignDepartmentMemberAction
{
    public function __construct(
        private OrgTransaction $tx,
        private DepartmentMemberRepository $members,
        private OrgOutbox $outbox,
        private UuidGenerator $uuids,
    ) {}

    public function execute(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
        string $userId,
        string $role = 'member',
        bool $isPrimary = false,
        bool $addOnly = false,
    ): DepartmentMemberRecord {
        $cid = OrgIdentifier::assertUuid($companyId, 'company_id');
        $did = OrgIdentifier::assertUuid($departmentId, 'department_id');
        $uid = OrgIdentifier::assertUuid($userId, 'user_id');

        try {
            $memberRole = DepartmentMemberRole::from($role);
        } catch (ValueError $e) {
            throw OrganizationProblems::validationFailed(sprintf('Invalid department member role "%s".', $role), previous: $e);
        }

        $memberId = $this->uuids->nextUuidV7();

        return $this->tx->run(function () use ($context, $memberId, $cid, $did, $uid, $memberRole, $isPrimary, $addOnly): DepartmentMemberRecord {
            $outcome = $this->members->upsertMember($memberId, $cid, $did, $uid, $memberRole->value, $isPrimary, $addOnly);
            if ($outcome === null) {
                throw OrganizationProblems::fromCode('department_member_already_assigned', 409);
            }

            if ($outcome['created'] || $outcome['previousRole'] !== $memberRole->value || $outcome['previousPrimary'] !== $isPrimary) {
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
