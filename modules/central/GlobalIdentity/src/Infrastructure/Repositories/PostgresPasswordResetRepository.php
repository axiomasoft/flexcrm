<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordResetRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;

final readonly class PostgresPasswordResetRepository implements PasswordResetRepositoryPort
{
    public function __construct(private IdentityDatabase $database) {}

    public function enqueue(string $id, string $ciphertext, string $tokenDigest, DateTimeImmutable $expiresAt): void
    {
        $this->database->connection()->table('identity.cp_identities_password_resets')->insert([
            'id' => $id,
            'request_ciphertext' => $ciphertext,
            'token_digest' => $tokenDigest,
            'expires_at' => $expiresAt,
        ]);
    }

    public function lockNextPendingJob(DateTimeImmutable $now): ?object
    {
        return $this->database->connection()
            ->table('identity.cp_identities_password_resets')
            ->whereNull('sent_at')
            ->where('expires_at', '>', $now)
            ->where(static fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', $now))
            ->orderBy('created_at')
            ->lock('FOR UPDATE SKIP LOCKED')
            ->first();
    }

    public function findEligibleIdentityForReset(string $email, string $jobCreatedAt): ?object
    {
        return $this->database->connection()
            ->table('identity.cp_identities')
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->whereRaw('email_normalized = lower(btrim(?))', [$email])
            ->where('created_at', '<=', $jobCreatedAt)
            ->where(static fn ($query) => $query->whereNull('password_changed_at')->orWhere('password_changed_at', '<', $jobCreatedAt))
            ->first();
    }

    public function leaseJob(
        string $jobId,
        ?string $identityId,
        ?int $globalEpoch,
        string $leaseId,
        DateTimeImmutable $leaseUntil,
    ): void {
        $this->database->connection()
            ->table('identity.cp_identities_password_resets')
            ->where('id', $jobId)
            ->update([
                'identity_id' => $identityId,
                'issued_global_epoch' => $globalEpoch,
                'lease_id' => $leaseId,
                'lease_until' => $leaseUntil,
            ]);
    }

    public function markSent(string $jobId, string $leaseId, DateTimeImmutable $sentAt): void
    {
        $this->database->connection()
            ->table('identity.cp_identities_password_resets')
            ->where('id', $jobId)
            ->where('lease_id', $leaseId)
            ->update([
                'sent_at' => $sentAt,
                'request_ciphertext' => '',
                'lease_until' => null,
            ]);
    }

    public function pruneExpired(DateTimeImmutable $now): void
    {
        $this->database->connection()
            ->table('identity.cp_identities_password_resets')
            ->where('expires_at', '<=', $now)
            ->delete();
    }

    public function findValidResetToken(
        string $identityId,
        string $tokenDigest,
        int $globalEpoch,
        DateTimeImmutable $now,
    ): ?object {
        return $this->database->connection()
            ->table('identity.cp_identities_password_resets')
            ->where('identity_id', $identityId)
            ->where('token_digest', $tokenDigest)
            ->where('issued_global_epoch', $globalEpoch)
            ->where('expires_at', '>', $now)
            ->first();
    }

    public function deleteForIdentity(string $identityId): void
    {
        $this->database->connection()
            ->table('identity.cp_identities_password_resets')
            ->where('identity_id', $identityId)
            ->delete();
    }
}
