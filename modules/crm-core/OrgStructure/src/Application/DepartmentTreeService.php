<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentMemberRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\DepartmentMemberRecord;
use FlexCrm\Modules\OrgStructure\Contracts\Data\DepartmentNode;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Data\TreeMoveResult;
use FlexCrm\Modules\OrgStructure\Contracts\DepartmentTreeServiceInterface;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Domain\DepartmentMemberRole;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use FlexCrm\Modules\OrgStructure\Domain\TreeMovePlanner;
use ValueError;

final readonly class DepartmentTreeService implements DepartmentTreeServiceInterface
{
    public function __construct(
        private OrgTransactionPort $tx,
        private DepartmentRepositoryPort $departments,
        private DepartmentMemberRepositoryPort $members,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
        private TreeMovePlanner $planner = new TreeMovePlanner(),
    ) {}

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
        $cid = OrgIdentifier::assertUuid($companyId, 'company_id');
        $trimmedName = trim($name);
        if ($trimmedName === '') {
            throw new OrgValidationException('Department name must be non-empty.');
        }

        $id = $departmentId !== null
            ? OrgIdentifier::assertUuid($departmentId, 'department_id')
            : $this->uuids->nextUuidV7();
        $parent = $parentId !== null ? OrgIdentifier::assertUuid($parentId, 'parent_id') : null;
        $head = $headUserId !== null ? OrgIdentifier::assertUuid($headUserId, 'head_user_id') : null;
        $label = OrgIdentifier::departmentLabel($id);

        return $this->tx->run(function () use (
            $context,
            $cid,
            $id,
            $parent,
            $label,
            $trimmedName,
            $code,
            $head,
            $sortOrder,
        ): DepartmentNode {
            if (!$this->tx->acquireAdvisoryXactLock(self::lockKey($cid))) {
                throw new OrgConcurrencyException('Concurrent department hierarchy mutation in progress.');
            }

            $parentPath = null;
            if ($parent !== null) {
                $parentNode = $this->departments->findById($cid, $parent);
                if ($parentNode === null) {
                    throw new OrgNotFoundException(sprintf('Parent department "%s" not found.', $parent));
                }
                $parentPath = $parentNode->path;
            }

            $path = $this->planner->childPath($parentPath, $label);
            $node = new DepartmentNode(
                id: $id,
                companyId: $cid,
                parentId: $parent,
                label: $label,
                path: $path,
                name: $trimmedName,
                code: $code,
                headUserId: $head,
                sortOrder: $sortOrder,
            );

            $this->departments->insert($node);
            $orgEpoch = $this->departments->currentOrgEpoch();

            $event = new OrgDomainEvent(
                eventId: $this->uuids->nextUuidV7(),
                eventType: 'org.department.created',
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                orderingKey: 'org:department:'.$id,
                payload: [
                    'company_id' => $cid,
                    'department_id' => $id,
                    'parent_id' => $parent,
                    'path' => $path,
                    'org_epoch' => $orgEpoch,
                ],
            );
            $this->outbox->publish($context, $event, $orgEpoch, $orgEpoch, $cid);

            return $node;
        });
    }

    public function moveSubtree(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
        ?string $newParentId,
    ): TreeMoveResult {
        $cid = OrgIdentifier::assertUuid($companyId, 'company_id');
        $id = OrgIdentifier::assertUuid($departmentId, 'department_id');
        $targetParentId = $newParentId !== null ? OrgIdentifier::assertUuid($newParentId, 'new_parent_id') : null;

        return $this->tx->run(function () use ($context, $cid, $id, $targetParentId): TreeMoveResult {
            if (!$this->tx->acquireAdvisoryXactLock(self::lockKey($cid))) {
                throw new OrgConcurrencyException('Concurrent department hierarchy mutation in progress.');
            }

            $moving = $this->departments->findById($cid, $id);
            if ($moving === null) {
                throw new OrgNotFoundException(sprintf('Department "%s" not found.', $id));
            }

            $newParentPath = null;
            if ($targetParentId !== null) {
                $targetParent = $this->departments->findById($cid, $targetParentId);
                if ($targetParent === null) {
                    throw new OrgNotFoundException(sprintf('Target parent department "%s" not found.', $targetParentId));
                }
                $newParentPath = $targetParent->path;
            }

            $subtreeNodes = array_map(
                static fn (DepartmentNode $node): array => ['id' => $node->id, 'path' => $node->path],
                $this->departments->findSubtree($cid, $moving->path),
            );
            $plan = $this->planner->planMove($id, $moving->path, $targetParentId, $newParentPath, $subtreeNodes);

            $rewritten = $this->departments->updatePaths($cid, $id, $targetParentId, $plan['rewrites']);
            if ($rewritten !== count($plan['rewrites'])) {
                throw new OrgValidationException('The current scope cannot update the complete department subtree.');
            }
            $orgEpoch = $this->departments->currentOrgEpoch();

            $event = new OrgDomainEvent(
                eventId: $this->uuids->nextUuidV7(),
                eventType: 'org.department.moved',
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                orderingKey: 'org:department:'.$id,
                payload: [
                    'company_id' => $cid,
                    'department_id' => $id,
                    'parent_id' => $targetParentId,
                    'old_path' => $moving->path,
                    'new_path' => $plan['newRootPath'],
                    'org_epoch' => $orgEpoch,
                ],
            );
            $this->outbox->publish($context, $event, $orgEpoch, $orgEpoch, $cid);

            return new TreeMoveResult(
                nodeId: $id,
                oldPath: $moving->path,
                newPath: $plan['newRootPath'],
                rewrittenCount: $rewritten,
                orgEpoch: $orgEpoch,
            );
        });
    }

    public function archiveDepartment(OrgActorContext $context, string $companyId, string $departmentId): int
    {
        $cid = OrgIdentifier::assertUuid($companyId, 'company_id');
        $id = OrgIdentifier::assertUuid($departmentId, 'department_id');

        return $this->tx->run(function () use ($context, $cid, $id): int {
            if (!$this->tx->acquireAdvisoryXactLock(self::lockKey($cid))) {
                throw new OrgConcurrencyException('Concurrent department hierarchy mutation in progress.');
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

    public function assignMember(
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

    public function removeMember(OrgActorContext $context, string $companyId, string $departmentId, string $userId): void
    {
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

    private static function lockKey(string $companyId): string
    {
        return 'flexcrm:org_tree:departments:'.$companyId;
    }
}
