<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Pure role contract for `sales.contacts` persistence and company transfer semantics.
 *
 * @phpstan-type ContactRecord array<string, mixed>
 */
interface ContactRepository
{
    /**
     * @return ContactRecord|null
     */
    #[\NoDiscard]
    public function findById(string $companyId, string $id): ?array;

    /**
     * @return ContactRecord|null
     */
    #[\NoDiscard]
    public function findForUpdate(string $companyId, string $id): ?array;

    /**
     * Idempotent upsert via PG 19 `INSERT ... ON CONFLICT (...) DO SELECT FOR UPDATE RETURNING *`.
     *
     * @param array<string, mixed> $attributes
     * @return array{record: ContactRecord, created: bool}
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
     * Updates the contact's `client_company_id` while leaving closed deals bound to their original company.
     *
     * @return ContactRecord
     */
    #[\NoDiscard]
    public function transferClientCompany(
        string $companyId,
        string $contactId,
        string $newClientCompanyId,
        int $expectedVersion,
    ): array;

    /**
     * @return list<ContactRecord>
     */
    #[\NoDiscard]
    public function search(string $companyId, string $query, int $limit = 25, ?string $after = null): array;
}
