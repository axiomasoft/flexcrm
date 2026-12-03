<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Organization\Application\Ports\CompanyRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Organization\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Domain\RussianCompanyRequisites;

final readonly class UpdateCompanyAction
{
    public function __construct(
        private OrgTransactionPort $tx,
        private CompanyRepositoryPort $companies,
        private MoveCompanySubtreeAction $moveAction,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
    ) {}

    /**
     * Updates company metadata and/or parent placement. Uses monotonic row version sequence
     * so non-move metadata edits never collide on outbox (ordering_key, ordering_seq).
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(OrgActorContext $context, string $companyId, array $data): void
    {
        $id = OrgIdentifier::assertUuid($companyId, 'company_id');
        if ($data === []) {
            throw new OrgValidationException('No company fields provided for update.');
        }

        $requisites = new RussianCompanyRequisites(
            is_string($data['inn'] ?? null) ? $data['inn'] : null,
            is_string($data['kpp'] ?? null) ? $data['kpp'] : null,
            is_string($data['ogrn'] ?? null) ? $data['ogrn'] : null,
        );
        $changes = array_intersect_key($data, array_flip(['name', 'short_name', 'inn', 'kpp', 'ogrn']));
        if (array_key_exists('name', $changes)) {
            $trimmed = is_string($changes['name']) ? trim($changes['name']) : '';
            if ($trimmed === '') {
                throw new OrgValidationException('Company name must be non-empty.');
            }
            $changes['name'] = $trimmed;
        }
        foreach (['inn', 'kpp', 'ogrn'] as $field) {
            if (array_key_exists($field, $changes)) {
                $changes[$field] = $requisites->{$field};
            }
        }

        $this->tx->run(function () use ($context, $id, $data, $changes): void {
            $current = $this->companies->findById($id);
            if ($current === null) {
                throw new OrgNotFoundException(sprintf('Company "%s" not found.', $id));
            }

            $hasParent = array_key_exists('parent_id', $data);
            $newParentId = $hasParent && is_string($data['parent_id']) ? $data['parent_id'] : null;
            $moved = $hasParent && $newParentId !== $current->parentCompanyId;
            if ($moved) {
                $this->moveAction->execute($context, $id, $newParentId);
            }

            if ($changes !== []) {
                $versionSeq = $this->companies->updateMetadata($id, $changes);
                if (!$moved) {
                    $orgEpoch = $this->companies->currentOrgEpoch();
                    $orderingSeq = max($orgEpoch, $versionSeq);
                    $event = new OrgDomainEvent(
                        eventId: $this->uuids->nextUuidV7(),
                        eventType: 'org.company.updated',
                        occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                        orderingKey: 'org:company:'.$id,
                        payload: [
                            'company_id' => $id,
                            'parent_company_id' => $current->parentCompanyId,
                            'old_path' => $current->path,
                            'new_path' => $current->path,
                            'org_epoch' => $orgEpoch,
                        ],
                    );
                    $this->outbox->publish($context, $event, $orderingSeq, $orgEpoch, $id);
                }
            }
        });
    }
}
