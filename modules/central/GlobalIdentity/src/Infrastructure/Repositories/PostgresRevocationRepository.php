<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\RevocationRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;

final readonly class PostgresRevocationRepository implements RevocationRepositoryPort
{
    public function __construct(private IdentityDatabase $database) {}

    public function revokeAllSessionsAndRefreshTokens(string $identity, DateTimeImmutable $revokedAt): void
    {
        $db = $this->database->connection();
        foreach (['cp_refresh_tokens', 'cp_idp_sessions'] as $table) {
            $db->table('identity.'.$table)
                ->where('identity_id', $identity)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $revokedAt]);
        }
    }

    public function revokeAllActivePersonalAccessTokens(string $identity, DateTimeImmutable $revokedAt): array
    {
        $tokens = $this->database->connection()
            ->table('identity.cp_identities_pat')
            ->where('tokenable_id', $identity)
            ->whereNull('revoked_at');
        $revoked = $tokens->get(['id', 'account_id'])->all();
        $tokens->update(['revoked_at' => $revokedAt]);

        return $revoked;
    }

    public function upsertEpoch(
        string $scope,
        string $identity,
        string $account,
        int $epoch,
        string $reason,
        DateTimeImmutable $updatedAt,
    ): void {
        $this->database->connection()->table('identity.cp_revocation_epochs')->upsert([[
            'scope_type' => $scope,
            'identity_id' => $identity,
            'account_id' => $account,
            'epoch' => $epoch,
            'reason' => $reason,
            'updated_at' => $updatedAt,
        ]], ['scope_type', 'identity_id', 'account_id'], ['epoch', 'reason', 'updated_at']);
    }

    public function incrementPatEpoch(string $identity, string $account): void
    {
        $this->database->connection()->statement(<<<'SQL'
            INSERT INTO identity.cp_revocation_epochs (scope_type, identity_id, account_id, reason, pat_epoch)
            VALUES ('account_member', ?, ?, 'pat_revoked', 1)
            ON CONFLICT (scope_type, identity_id, account_id) DO UPDATE
               SET pat_epoch = identity.cp_revocation_epochs.pat_epoch + 1, updated_at = pg_catalog.now()
        SQL, [$identity, $account]);
    }
}
