<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Contracts;

/**
 * Purge integration supplied by the vertical. Implementations must apply tenant
 * scope throughout and serialize the local hold check with hold creation.
 */
interface VerticalLifecyclePort
{
    /** @return iterable<list<string>> All Files entity references in batches of at most 500. */
    public function fileEntityBatches(): iterable;

    /** Confirm independently approved purge for this account, slot, operation and actor. */
    public function approvedForPurge(string $accountId, string $slot, string $operationId, string $actorId): bool;

    public function hasLocalLegalHold(): bool;

    /** Delete local rows in batches of at most 500, in reverse dependency order. */
    public function deleteArchivedRows(): void;
}
