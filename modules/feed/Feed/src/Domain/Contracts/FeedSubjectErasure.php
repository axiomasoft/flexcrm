<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Domain\Contracts;

use FlexChassis\Kernel\Scope\ScopeContext;

/**
 * Intra-cell contract for bounded, idempotent 152-FZ subject erasure inside Feed-owned storage.
 */
interface FeedSubjectErasure
{
    public function verifyInventory(ScopeContext $scope): void;

    /**
     * Purges or anonymizes up to $batchSize subject records inside Feed storage.
     *
     * @param list<array<string, mixed>> $heldArtifacts
     * @param array<string, mixed> $checkpoint
     * @return array<string, mixed>|null Next durable checkpoint, or null once Feed erasure is complete.
     */
    public function purgeBatch(
        ScopeContext $scope,
        string $erasureJobId,
        string $subjectId,
        string $subjectType,
        string $erasureMode,
        string $leaseToken,
        array $heldArtifacts,
        array $checkpoint,
        int $batchSize,
    ): ?array;
}
