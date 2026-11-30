<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use Illuminate\Database\Connection;

final readonly class RevocationService
{
    public function __construct(
        private IdentityDatabase $database,
        private IdentityService $identities,
        private IdentityEvents $events,
        private RedisRevocation $redis,
    ) {}

    public function logoutAll(string $identity, bool $includeTokens, string $reason = 'logout_all'): void
    {
        $this->database->transaction(function (Connection $db) use ($identity, $includeTokens, $reason): void {
            $this->identities->lock($db, $identity);
            $epoch = $this->global($db, $identity, $reason);
            if ($includeTokens) {
                $tokens = $db->table('identity.cp_identities_pat')->where('tokenable_id', $identity)->whereNull('revoked_at');
                $revoked = $tokens->get(['id', 'account_id']);
                $tokens->update(['revoked_at' => now()]);
                foreach ($revoked as $token) {
                    $this->token($db, $identity, $token->account_id, $token->id, $epoch);
                }
            }
        });
    }

    /** The caller holds the identity row lock. */
    public function global(Connection $db, string $identity, string $reason): int
    {
        $row = $db->selectOne(
            'UPDATE identity.cp_identities SET global_revocation_epoch = global_revocation_epoch + 1 WHERE id = ? RETURNING global_revocation_epoch',
            [$identity], false,
        );
        $epoch = (int) $row->global_revocation_epoch;
        foreach (['cp_refresh_tokens', 'cp_idp_sessions'] as $table) {
            $db->table('identity.'.$table)->where('identity_id', $identity)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
        $this->epoch($db, 'global_identity', $identity, IdentityEvents::GLOBAL_ACCOUNT, $epoch, $reason);
        $this->events->append($db, 'identity.revocation_epoch.bumped', $identity, [
            'identity_id' => $identity, 'global_revocation_epoch' => $epoch,
        ]);
        $this->redis->afterCommit($db, 'rev:global:'.$identity, $epoch);

        return $epoch;
    }

    public function membership(Connection $db, string $identity, string $account, int $epoch, string $reason, string $trace): void
    {
        $this->epoch($db, 'account_member', $identity, $account, $epoch, $reason);
        $this->events->append($db, 'identity.membership.revoked', $identity, [
            'identity_id' => $identity, 'account_id' => $account, 'revocation_epoch' => $epoch, 'reason' => $reason,
        ], $account, $trace);
        $this->redis->afterCommit($db, 'rev:acc:'.$account.':'.$identity, $epoch);
    }

    /** The caller holds the identity row lock and has marked the PAT revoked. */
    public function token(Connection $db, string $identity, string $account, string $id, int $globalEpoch, ?string $trace = null): void
    {
        $db->statement(<<<'SQL'
            INSERT INTO identity.cp_revocation_epochs (scope_type, identity_id, account_id, reason, pat_epoch)
            VALUES ('account_member', ?, ?, 'pat_revoked', 1)
            ON CONFLICT (scope_type, identity_id, account_id) DO UPDATE
               SET pat_epoch = identity.cp_revocation_epochs.pat_epoch + 1, updated_at = pg_catalog.now()
        SQL, [$identity, $account]);
        $this->events->append($db, 'identity.revocation_epoch.bumped', $identity, [
            'identity_id' => $identity, 'global_revocation_epoch' => $globalEpoch,
            'pat_id' => $id, 'pat_revocation_epoch' => 1,
        ], $account, $trace);
        $this->redis->afterCommit($db, 'rev:pat:'.$id, 1);
    }

    private function epoch(Connection $db, string $scope, string $identity, string $account, int $epoch, string $reason): void
    {
        $db->table('identity.cp_revocation_epochs')->upsert([[
            'scope_type' => $scope, 'identity_id' => $identity, 'account_id' => $account,
            'epoch' => $epoch, 'reason' => $reason, 'updated_at' => now(),
        ]], ['scope_type', 'identity_id', 'account_id'], ['epoch', 'reason', 'updated_at']);
    }
}
