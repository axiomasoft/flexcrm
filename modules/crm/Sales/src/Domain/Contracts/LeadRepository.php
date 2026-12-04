<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Pure role contract for `sales.leads` persistence.
 *
 * @phpstan-type LeadRecord array<string, mixed>
 */
interface LeadRepository
{
    /**
     * @return LeadRecord|null
     */
    #[\NoDiscard]
    public function findById(string $companyId, string $leadId): ?array;

    /**
     * @return LeadRecord|null
     */
    #[\NoDiscard]
    public function findForUpdate(string $companyId, string $leadId): ?array;

    /**
     * @param array<string, mixed> $attributes
     * @return LeadRecord
     */
    #[\NoDiscard]
    public function create(array $attributes, OperationContext $ctx): array;

    /**
     * @return LeadRecord
     */
    #[\NoDiscard]
    public function markConverted(string $companyId, string $leadId, int $expectedVersion, string $dealId, string $actorUserId): array;

    /**
     * @return list<LeadRecord>
     */
    #[\NoDiscard]
    public function search(string $companyId, ?string $query = null, ?string $status = null, int $limit = 25, ?string $after = null): array;
}
