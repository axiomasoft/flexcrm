<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

use FlexChassis\Kernel\Events\DomainEvent;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Pure role contract for duplicate detection, ascending-UUID `FOR NO KEY UPDATE` locking,
 * and `sales.merge_redirects` persistence.
 *
 * @phpstan-type DuplicateCandidateRecord array<string, mixed>
 * @phpstan-type MergePairRecord array<string, array<string, mixed>>
 */
interface DuplicateFinder
{
    /**
     * @return list<DuplicateCandidateRecord>
     */
    #[\NoDiscard]
    public function findDuplicates(
        string $companyId,
        string $entityKind,
        ?string $inn = null,
        ?string $email = null,
        ?string $phone = null,
        ?string $query = null,
        int $limit = 20,
    ): array;

    /**
     * Locks `[sourceId, targetId]` strictly in ascending UUID order via `FOR NO KEY UPDATE`.
     *
     * @return MergePairRecord Map keyed by record UUID in lock acquisition order
     */
    #[\NoDiscard]
    public function lockPairForMerge(
        string $companyId,
        string $entityKind,
        string $sourceId,
        string $targetId,
    ): array;

    /**
     * Writes `sales.merge_redirects`, archives `sourceId`, updates `targetId` version,
     * and emits outbox events (`core.entity.merged.v1` + `sales.entity.merged.v1`).
     *
     * @return array{redirect_id: string, surviving_version: int}
     */
    #[\NoDiscard]
    public function recordMergeRedirectAndArchiveSource(
        string $companyId,
        string $entityKind,
        string $sourceId,
        string $targetId,
        string $mergeOperationId,
        string $actorUserId,
        DomainEvent $event,
        OperationContext $ctx,
    ): array;
}
