<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Pure role contract for `sales.requests` persistence.
 *
 * @phpstan-type LeadRequestRecord array<string, mixed>
 */
interface LeadRequestRepository
{
    /**
     * @return LeadRequestRecord|null
     */
    #[\NoDiscard]
    public function findById(string $companyId, string $requestId): ?array;

    /**
     * @return LeadRequestRecord|null
     */
    #[\NoDiscard]
    public function findForUpdate(string $companyId, string $requestId): ?array;

    /**
     * @param array<string, mixed> $attributes
     * @return LeadRequestRecord
     */
    #[\NoDiscard]
    public function create(array $attributes, OperationContext $ctx): array;

    /**
     * @param array<string, mixed> $conversionRefs
     * @return LeadRequestRecord
     */
    #[\NoDiscard]
    public function markQualified(string $companyId, string $requestId, int $expectedVersion, array $conversionRefs): array;

    /**
     * @return list<LeadRequestRecord>
     */
    #[\NoDiscard]
    public function search(string $companyId, ?string $query = null, ?string $status = null, int $limit = 25, ?string $after = null): array;
}
