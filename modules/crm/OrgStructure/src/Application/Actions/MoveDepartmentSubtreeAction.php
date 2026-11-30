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
use FlexCrm\Modules\OrgStructure\Contracts\Data\TreeMoveResult;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use FlexCrm\Modules\OrgStructure\Domain\TreeMovePlanner;

final readonly class MoveDepartmentSubtreeAction
{
    public function __construct(
        private OrgTransactionPort $tx,
        private DepartmentRepositoryPort $departments,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
        private TreeMovePlanner $planner = new TreeMovePlanner(),
    ) {}

    public function execute(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
        ?string $newParentId,
    ): TreeMoveResult {
        $cid = OrgIdentifier::assertUuid($companyId, 'company_id');
        $id = OrgIdentifier::assertUuid($departmentId, 'department_id');
        $targetParentId = $newParentId !== null ? OrgIdentifier::assertUuid($newParentId, 'new_parent_id') : null;

        return $this->tx->run(function () use ($context, $cid, $id, $targetParentId): TreeMoveResult {
            if (!$this->tx->acquireAdvisoryXactLock(CreateDepartmentAction::lockKey($cid))) {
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

            if ($moving->parentId === $targetParentId) {
                return new TreeMoveResult($id, $moving->path, $moving->path, 0, $this->departments->currentOrgEpoch());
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

            return new TreeMoveResult($id, $moving->path, $plan['newRootPath'], $rewritten, $orgEpoch);
        });
    }
}
