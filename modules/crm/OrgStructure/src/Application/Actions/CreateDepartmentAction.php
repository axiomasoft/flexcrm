<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\DepartmentNode;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use FlexCrm\Modules\OrgStructure\Domain\TreeMovePlanner;

final readonly class CreateDepartmentAction
{
    public function __construct(
        private OrgTransactionPort $tx,
        private DepartmentRepositoryPort $departments,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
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
            throw new OrgValidationException('Department name must be non-empty.');
        }

        $id = $departmentId !== null ? OrgIdentifier::assertUuid($departmentId, 'department_id') : $this->uuids->nextUuidV7();
        $parent = $parentId !== null ? OrgIdentifier::assertUuid($parentId, 'parent_id') : null;
        $head = $headUserId !== null ? OrgIdentifier::assertUuid($headUserId, 'head_user_id') : null;
        $label = OrgIdentifier::departmentLabel($id);

        return $this->tx->run(function () use (
            $context, $cid, $id, $parent, $label, $trimmedName, $code, $head, $sortOrder,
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
