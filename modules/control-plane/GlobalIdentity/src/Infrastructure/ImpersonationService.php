<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Domain\Identifier;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use Illuminate\Database\Connection;

final readonly class ImpersonationService
{
    public function __construct(
        private IdentityDatabase $database,
        private IdentityService $identities,
        private MembershipService $memberships,
        private Ed25519AssertionIssuer $assertions,
    ) {}

    /** Called by the support authority with separately authenticated support and approver IDs. */
    public function grant(string $support, string $approver, string $target, string $account, string $ticket, string $reason, int $ttl): string
    {
        if ($support === $approver || $support === $target || $approver === $target || $ttl < 1 || $ttl > 14400
            || !Identifier::valid($support) || !Identifier::valid($approver) || !Identifier::valid($target) || !Identifier::valid($account)
            || trim($ticket) === '' || trim($reason) === '') {
            throw new IdentityProblem('invalid_impersonation_grant', 422);
        }
        $db = $this->database->connection();
        $now = now();

        return $db->table('identity.cp_impersonation_grants')->insertGetId([
            'support_identity_id' => $support, 'approved_by_identity_id' => $approver, 'target_identity_id' => $target,
            'target_account_id' => $account, 'ticket_ref' => $ticket, 'reason' => $reason, 'created_at' => $now,
            'expires_at' => $now->copy()->addSeconds($ttl),
        ]);
    }

    public function mint(string $grant, string $authenticatedSupport): string
    {
        $this->database->refuseInsideTransaction('identity_proof_unavailable');
        $key = $this->assertions->prepare();

        return $this->database->transaction(function (Connection $db) use ($grant, $authenticatedSupport, $key): string {
            $row = $db->table('identity.cp_impersonation_grants')->where('id', $grant)
                ->where('support_identity_id', $authenticatedSupport)->whereNull('revoked_at')
                ->where('expires_at', '>=', now()->addSeconds(Ed25519AssertionIssuer::TTL))->lockForUpdate()->first()
                ?? throw new IdentityProblem('invalid_impersonation_grant', 403);
            $ids = [$authenticatedSupport, $row->target_identity_id];
            sort($ids, SORT_STRING);
            $principals = [];
            foreach ($ids as $id) {
                $principals[$id] = $this->identities->lock($db, $id);
            }
            $membership = $this->memberships->activeAccount($db, $row->target_identity_id, $row->target_account_id);

            return $this->assertions->issue(
                $key, $row->target_identity_id, $row->target_account_id,
                (int) $principals[$row->target_identity_id]->global_revocation_epoch,
                (int) $membership->account_revocation_epoch, (int) $membership->policy_epoch, now()->timestamp,
                ['support_identity_id' => $authenticatedSupport, 'target_identity_id' => $row->target_identity_id,
                    'support_rev_epoch' => (int) $principals[$authenticatedSupport]->global_revocation_epoch,
                    'impersonation_grant_id' => $row->id],
            );
        });
    }
}
