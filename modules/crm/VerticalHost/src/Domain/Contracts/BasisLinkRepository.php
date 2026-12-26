<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Contracts;

use FlexCrm\Modules\VerticalHost\Domain\Entities\BasisLink;

interface BasisLinkRepository
{
    /**
     * @return array{link_id: string, inserted: bool, link_state: string, target_doc_id: ?string, legacy_write_frozen: bool}
     */
    #[\NoDiscard]
    public function upsert(BasisLink $link): array;

    #[\NoDiscard]
    public function findByBasisKey(string $accountId, string $companyId, string $basisKeySha256): ?BasisLink;

    /**
     * @return list<BasisLink>
     */
    #[\NoDiscard]
    public function findBySource(string $accountId, string $companyId, string $sourceKind, string $sourceId): array;

    /**
     * @return list<BasisLink>
     */
    #[\NoDiscard]
    public function findByLegacyExternalEntityId(string $accountId, string $companyId, string $legacyExternalEntityId): array;

    #[\NoDiscard]
    public function isLegacyWriteFrozen(string $accountId, string $companyId, string $sourceKind, string $sourceId): bool;
}
