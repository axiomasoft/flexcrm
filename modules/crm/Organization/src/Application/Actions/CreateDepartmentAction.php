<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentNode;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Domain\TreeMovePlanner;

final readonly class CreateDepartmentAction
{
    public function __construct(
        private OrgTransaction $tx,
        private DepartmentRepository $departments,
        private OrgOutbox $outbox,
        private UuidGenerator $uuids,
        private TreeMovePlanner $planner = new TreeMovePlanner(),
    ) {}

    public static function lockKey(string $companyId): string
    {
        return 'flexcrm:org_tree:departments:'.$companyId;
    }

    public function execute(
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
            throw OrganizationProblems::validationFailed('Department name must be non-empty.');
        }

        $id = $departmentId !== null ? OrgIdentifier::assertUuid($departmentId, 'department_id') : $this->uuids->nextUuidV7();
        $parent = $parentId !== null ? OrgIdentifier::assertUuid($parentId, 'parent_id') : null;
        $head = $headUserId !== null ? OrgIdentifier::assertUuid($headUserId, 'head_user_id') : null;
        $label = OrgIdentifier::departmentLabel($id);

        return $this->tx->run(function () use (
            $context, $cid, $id, $parent, $label, $trimmedName, $code, $head, $sortOrder,
        ): DepartmentNode {
            if (!$this->tx->acquireAdvisoryXactLock(self::lockKey($cid))) {
                throw OrganizationProblems::concurrencyConflict('Concurrent department hierarchy mutation in progress.');
            }

            $parentPath = null;
            if ($parent !== null) {
                $parentNode = $this->departments->findById($cid, $parent);
                if ($parentNode === null) {
                    throw OrganizationProblems::nodeNotFound(sprintf('Parent department "%s" not found.', $parent));
                }
                $parentPath = $parentNode->path;
            }

            $path = $this->planner->childPath($parentPath, $label);
            $node = new DepartmentNode(
                id: $id, companyId: $cid, parentId: $parent, label: $label,
                path: $path, name: $trimmedName, code: $code, headUserId: $head, sortOrder: $sortOrder,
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
}
