<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\AiFina;

/**
 * Port for fetching exact immutable Commerce invoice snapshots by `(accountId, companyId, sourceInvoiceId, settlementPartId, revision)`.
 * Implementations MUST return `null` when the requested revision does not exist; falling back to "latest" is forbidden (`C44a`, `Z287`).
 */
interface AuthoritativeInvoiceSnapshotSource
{
    public function findExactRevision(
        string $accountId,
        string $companyId,
        string $sourceInvoiceId,
        string $settlementPartId,
        int $revision,
    ): ?AuthoritativeInvoiceSnapshot;

    /**
     * Lists available revision numbers purely for diagnostic context on refusal.
     * Callers MUST NOT auto-select any returned revision.
     *
     * @return list<int>
     */
    public function listAvailableRevisions(
        string $accountId,
        string $companyId,
        string $sourceInvoiceId,
        string $settlementPartId,
    ): array;
}
