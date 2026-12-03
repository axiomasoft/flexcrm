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
use FlexCrm\Modules\Organization\Contracts\Data\CompanyNode;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Data\TreeMoveResult;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Domain\TreeMovePlanner;

final readonly class MoveCompanySubtreeAction
{
    public function __construct(
        private OrgTransaction $tx,
        private CompanyRepository $companies,
        private OrgOutbox $outbox,
        private UuidGenerator $uuids,
        private TreeMovePlanner $planner = new TreeMovePlanner(),
    ) {}

    public function execute(OrgActorContext $context, string $companyId, ?string $newParentCompanyId): TreeMoveResult
    {
        $id = OrgIdentifier::assertUuid($companyId, 'company_id');
        $targetParentId = $newParentCompanyId !== null
            ? OrgIdentifier::assertUuid($newParentCompanyId, 'new_parent_company_id')
            : null;

        return $this->tx->run(function () use ($context, $id, $targetParentId): TreeMoveResult {
            if (!$this->tx->acquireAdvisoryXactLock(CreateCompanyAction::COMPANIES_LOCK_KEY)) {
                throw OrganizationProblems::concurrencyConflict('Concurrent company hierarchy mutation in progress.');
            }

            $moving = $this->companies->findById($id);
            if ($moving === null) {
                throw OrganizationProblems::nodeNotFound(sprintf('Company "%s" not found.', $id));
            }
            if ($moving->isHoldingRoot && $targetParentId !== null) {
                throw OrganizationProblems::validationFailed('Holding root cannot be moved beneath another company.');
            }

            $newParentPath = null;
            if ($targetParentId !== null) {
                $targetParent = $this->companies->findById($targetParentId);
                if ($targetParent === null) {
                    throw OrganizationProblems::nodeNotFound(sprintf('Target parent company "%s" not found.', $targetParentId));
                }
                $newParentPath = $targetParent->path;
            }

            if ($moving->parentCompanyId === $targetParentId) {
                return new TreeMoveResult($id, $moving->path, $moving->path, 0, $this->companies->currentOrgEpoch());
            }

            $subtreeNodes = array_map(
                static fn (CompanyNode $node): array => ['id' => $node->id, 'path' => $node->path],
                $this->companies->findSubtree($moving->path),
            );
            $plan = $this->planner->planMove($id, $moving->path, $targetParentId, $newParentPath, $subtreeNodes);

            $rewritten = $this->companies->updatePaths($id, $targetParentId, $plan['rewrites']);
            if ($rewritten !== count($plan['rewrites'])) {
                throw OrganizationProblems::validationFailed('The current scope cannot update the complete company subtree.');
            }
            $orgEpoch = $this->companies->currentOrgEpoch();
            $orderingSeq = max($orgEpoch, $this->companies->versionSequence($id));

            $event = new OrgDomainEvent(
                eventId: $this->uuids->nextUuidV7(),
                eventType: 'org.company.updated',
                occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                orderingKey: 'org:company:'.$id,
                payload: [
                    'company_id' => $id,
                    'parent_company_id' => $targetParentId,
                    'old_path' => $moving->path,
                    'new_path' => $plan['newRootPath'],
                    'org_epoch' => $orgEpoch,
                ],
            );
            $this->outbox->publish($context, $event, $orderingSeq, $orgEpoch, $id);

            return new TreeMoveResult($id, $moving->path, $plan['newRootPath'], $rewritten, $orgEpoch);
        });
    }
}
