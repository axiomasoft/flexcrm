<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use DateTimeImmutable;

interface PasswordResetRepositoryPort
{
    public function enqueue(string $id, string $ciphertext, string $tokenDigest, DateTimeImmutable $expiresAt): void;

    public function lockNextPendingJob(DateTimeImmutable $now): ?object;

    public function findEligibleIdentityForReset(string $email, string $jobCreatedAt): ?object;

    public function leaseJob(
        string $jobId,
        ?string $identityId,
        ?int $globalEpoch,
        string $leaseId,
        DateTimeImmutable $leaseUntil,
    ): void;

    public function markSent(string $jobId, string $leaseId, DateTimeImmutable $sentAt): void;

    public function pruneExpired(DateTimeImmutable $now): void;

    public function findValidResetToken(
        string $identityId,
        string $tokenDigest,
        int $globalEpoch,
        DateTimeImmutable $now,
    ): ?object;

    public function deleteForIdentity(string $identityId): void;
}
