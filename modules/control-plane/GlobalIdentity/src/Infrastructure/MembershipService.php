<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class MembershipService
{
    public function __construct(
        private IdentityDatabase $database,
        private IdentityService $identities,
        private RevocationService $revocation,
    ) {}

    public function accounts(string $identity): array
    {
        $db = $this->database->connection();

        return $this->activeAccounts($db, $identity)->where('r.route_state', 'active')->orderBy('a.slug')->get([
            'm.account_id', 'a.slug', 'a.slug as display_name', 'm.membership_status as status', 'm.last_company_id',
        ])->all();
    }

    public function activeAccount(Connection $db, string $identity, string $account): object
    {
        $membership = $this->activeAccounts($db, $identity)->where('m.account_id', $account)
            ->first(['m.account_id', 'm.last_company_id', 'm.account_revocation_epoch', 'a.policy_epoch', 'r.route_state', 'r.incarnation'])
            ?? throw new IdentityProblem('membership_revoked', 403);
        if ($membership->route_state !== 'active') {
            throw new IdentityProblem('fenced_recovery_generation', 503);
        }

        return $membership;
    }

    public function revoke(string $identity, string $account, string $reason, string $trace): array
    {
        return $this->database->transaction(function (Connection $db) use ($identity, $account, $reason, $trace): array {
            $this->identities->lock($db, $identity);
            $memberships = $db->table('identity.cp_identity_accounts')->where('identity_id', $identity)->where('account_id', $account);
            $row = $memberships->first() ?? throw new IdentityProblem('membership_revoked', 403);
            $epoch = (int) $row->account_revocation_epoch;
            if ($row->membership_status !== 'removed') {
                ++$epoch;
                $memberships->update([
                    'membership_status' => 'removed', 'account_revocation_epoch' => $epoch, 'removed_at' => now(),
                ]);
                $db->table('identity.cp_idp_sessions')->where('identity_id', $identity)->where('active_account_id', $account)
                    ->update(['active_account_id' => null, 'active_company_id' => null]);
                $this->revocation->membership($db, $identity, $account, $epoch, $reason, $trace);
            }

            return ['account_id' => $account, 'identity_id' => $identity, 'revocation_epoch' => $epoch];
        });
    }

    private function activeAccounts(Connection $db, string $identity): Builder
    {
        return $db->table('identity.cp_identity_accounts as m')
            ->join('provisioning.cp_accounts as a', 'a.id', '=', 'm.account_id')
            ->join('provisioning.cp_control_routes as r', 'r.account_id', '=', 'm.account_id')
            ->where('m.identity_id', $identity)->where('m.membership_status', 'active')->whereNull('a.deleted_at');
    }
}
