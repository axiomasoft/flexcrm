<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Pure role contract for `sales.companies` and `sales.counterparty_identifiers` persistence.
 *
 * @phpstan-type CompanyRecord array<string, mixed>
 */
interface CompanyRepository
{
    /**
     * @return CompanyRecord|null
     */
    #[\NoDiscard]
    public function findById(string $companyId, string $id): ?array;

    /**
     * @return CompanyRecord|null
     */
    #[\NoDiscard]
    public function findForUpdate(string $companyId, string $id): ?array;

    /**
     * Idempotent upsert via PG 19 `INSERT ... ON CONFLICT (...) DO SELECT FOR UPDATE RETURNING *`.
     *
     * @param array<string, mixed> $attributes
     * @return array{record: CompanyRecord, created: bool}
     */
    #[\NoDiscard]
    public function upsertByIdentifier(
        string $accountId,
        string $companyId,
        string $ownerUserId,
        string $normalizedType,
        string $normalizedValue,
        array $attributes,
        OperationContext $ctx,
    ): array;

    /**
     * @param array<string, mixed> $changes
     * @return CompanyRecord
     */
    #[\NoDiscard]
    public function saveWithVersion(string $companyId, string $id, int $expectedVersion, array $changes): array;

    /**
     * @return list<CompanyRecord>
     */
    #[\NoDiscard]
    public function search(string $companyId, string $query, int $limit = 25, ?string $after = null): array;
}
