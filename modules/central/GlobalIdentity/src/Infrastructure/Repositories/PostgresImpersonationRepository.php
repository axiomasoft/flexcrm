<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\ImpersonationRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;

final readonly class PostgresImpersonationRepository implements ImpersonationRepositoryPort
{
    public function __construct(private IdentityDatabase $database) {}

    public function createGrant(
        string $support,
        string $approver,
        string $target,
        string $account,
        string $ticket,
        string $reason,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt,
    ): string {
        return (string) $this->database->connection()->table('identity.cp_impersonation_grants')->insertGetId([
            'support_identity_id' => $support,
            'approved_by_identity_id' => $approver,
            'target_identity_id' => $target,
            'target_account_id' => $account,
            'ticket_ref' => $ticket,
            'reason' => $reason,
            'created_at' => $createdAt,
            'expires_at' => $expiresAt,
        ]);
    }

    public function lockActiveGrant(string $grantId, string $supportIdentity, DateTimeImmutable $minimumExpiresAt): ?object
    {
        return $this->database->connection()
            ->table('identity.cp_impersonation_grants')
            ->where('id', $grantId)
            ->where('support_identity_id', $supportIdentity)
            ->whereNull('revoked_at')
            ->where('expires_at', '>=', $minimumExpiresAt)
            ->lockForUpdate()
            ->first();
    }

    public function hasLiveGrant(
        string $grantId,
        string $targetIdentity,
        string $supportIdentity,
        string $account,
        DateTimeImmutable $now,
    ): bool {
        return $this->database->connection()
            ->table('identity.cp_impersonation_grants')
            ->where([
                'id' => $grantId,
                'target_identity_id' => $targetIdentity,
                'support_identity_id' => $supportIdentity,
                'target_account_id' => $account,
            ])
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now)
            ->exists();
    }
}
