<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\InvitationRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;

final readonly class PostgresInvitationRepository implements InvitationRepositoryPort
{
    public function __construct(private IdentityDatabase $database) {}

    public function insertInvitation(
        string $id,
        string $account,
        string $company,
        string $role,
        string $inviter,
        string $email,
        DateTimeImmutable $expiresAt,
    ): void {
        $this->database->connection()->table('identity.cp_identities_invitations')->insert([
            'id' => $id,
            'account_id' => $account,
            'company_id' => $company,
            'role_id' => $role,
            'invited_by' => $inviter,
            'delivery_email' => $email,
            'expires_at' => $expiresAt,
        ]);
    }

    public function lockById(string $id): ?object
    {
        return $this->database->connection()
            ->table('identity.cp_identities_invitations')
            ->where('id', $id)
            ->lockForUpdate()
            ->first();
    }

    public function claimAcceptance(string $id, string $identity, string $acceptanceKey, ?int $accountEpoch): void
    {
        $this->database->connection()
            ->table('identity.cp_identities_invitations')
            ->where('id', $id)
            ->update([
                'accepting_identity' => $identity,
                'acceptance_key' => $acceptanceKey,
                'accepting_account_epoch' => $accountEpoch,
            ]);
    }

    public function lockClaimedById(string $id, string $identity): ?object
    {
        return $this->database->connection()
            ->table('identity.cp_identities_invitations')
            ->where('id', $id)
            ->where('accepting_identity', $identity)
            ->lockForUpdate()
            ->first();
    }

    public function markAccepted(string $id, string $identity, DateTimeImmutable $acceptedAt): void
    {
        $this->database->connection()
            ->table('identity.cp_identities_invitations')
            ->where('id', $id)
            ->where('accepting_identity', $identity)
            ->update(['accepted_at' => $acceptedAt, 'delivery_email' => '']);
    }
}
