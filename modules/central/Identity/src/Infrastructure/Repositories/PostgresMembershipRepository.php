<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Infrastructure\IdentityDatabase;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class PostgresMembershipRepository implements MembershipRepository
{
    private const ACCOUNT_COLUMNS = [
        'm.account_id',
        'a.slug',
        'a.slug as display_name',
        'm.membership_status as status',
        'm.last_company_id',
    ];

    public function __construct(private IdentityDatabase $database) {}

    public function listActiveAccounts(string $identity): array
    {
        return $this->orderedActiveAccounts($this->database->connection(), $identity)
            ->get(self::ACCOUNT_COLUMNS)
            ->all();
    }

    public function firstActiveAccount(string $identity): ?object
    {
        return $this->firstActiveAccountOn($this->database->connection(), $identity);
    }

    public function firstActiveAccountOn(Connection $db, string $identity): ?object
    {
        return $this->orderedActiveAccounts($db, $identity)
            ->limit(1)
            ->first(self::ACCOUNT_COLUMNS);
    }

    public function requireActiveAccount(string $identity, string $account): object
    {
        return $this->requireActiveAccountOn($this->database->connection(), $identity, $account);
    }

    public function requireActiveAccountOn(Connection $db, string $identity, string $account): object
    {
        $membership = $this->activeAccounts($db, $identity)
            ->where('m.account_id', $account)
            ->first(['m.account_id', 'm.last_company_id', 'm.account_revocation_epoch', 'a.policy_epoch', 'r.route_state', 'r.incarnation'])
            ?? throw IdentityProblems::forCode('membership_revoked', 403);
        if ($membership->route_state !== 'active') {
            throw IdentityProblems::forCode('fenced_recovery_generation', 503);
        }

        return $membership;
    }

    public function findMembership(string $identity, string $account): ?object
    {
        return $this->database->connection()
            ->table('identity.cp_identity_accounts')
            ->where('identity_id', $identity)
            ->where('account_id', $account)
            ->first();
    }

    public function markRemoved(string $identity, string $account, int $nextEpoch, DateTimeImmutable $removedAt): void
    {
        $this->database->connection()
            ->table('identity.cp_identity_accounts')
            ->where('identity_id', $identity)
            ->where('account_id', $account)
            ->update([
                'membership_status' => 'removed',
                'account_revocation_epoch' => $nextEpoch,
                'removed_at' => $removedAt,
            ]);
    }

    public function clearActiveAccountOnSessions(string $identity, string $account): void
    {
        $this->database->connection()
            ->table('identity.cp_idp_sessions')
            ->where('identity_id', $identity)
            ->where('active_account_id', $account)
            ->update(['active_account_id' => null, 'active_company_id' => null]);
    }

    public function touchLastAccessed(string $identity, string $account, DateTimeImmutable $accessedAt): void
    {
        $this->database->connection()
            ->table('identity.cp_identity_accounts')
            ->where('account_id', $account)
            ->where('identity_id', $identity)
            ->update(['last_accessed_at' => $accessedAt]);
    }

    public function findAccountRevocationEpoch(string $identity, string $account): ?int
    {
        $epoch = $this->database->connection()
            ->table('identity.cp_identity_accounts')
            ->where('identity_id', $identity)
            ->where('account_id', $account)
            ->value('account_revocation_epoch');

        return $epoch === null ? null : (int) $epoch;
    }

    public function activateMembership(string $identity, string $account, string $company, DateTimeImmutable $joinedAt): void
    {
        $db = $this->database->connection();
        $key = ['identity_id' => $identity, 'account_id' => $account];
        $db->table('identity.cp_identity_accounts')->insertOrIgnore($key + ['last_company_id' => $company]);
        $db->table('identity.cp_identity_accounts')
            ->where($key)
            ->where('membership_status', 'removed')
            ->update([
                'membership_status' => 'active',
                'removed_at' => null,
                'joined_at' => $joinedAt,
                'last_company_id' => $company,
            ]);
    }

    private function orderedActiveAccounts(Connection $db, string $identity): Builder
    {
        return $this->activeAccounts($db, $identity)
            ->where('r.route_state', 'active')
            ->orderBy('a.slug');
    }

    private function activeAccounts(Connection $db, string $identity): Builder
    {
        return $db->table('identity.cp_identity_accounts as m')
            ->join('provisioning.cp_accounts as a', 'a.id', '=', 'm.account_id')
            ->join('provisioning.cp_control_routes as r', 'r.account_id', '=', 'm.account_id')
            ->where('m.identity_id', $identity)
            ->where('m.membership_status', 'active')
            ->whereNull('a.deleted_at');
    }
}
