<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\ImpersonationRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;

final readonly class MintImpersonationAssertionAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private MembershipRepository $memberships,
        private ImpersonationRepository $impersonations,
        private Ed25519AssertionIssuer $assertions,
        private Clock $clock,
    ) {}

    public function execute(string $grant, string $authenticatedSupport): string
    {
        $this->transactions->refuseInsideTransaction('identity_proof_unavailable');
        $key = $this->assertions->prepare();

        try {
            return $this->transactions->transaction(function () use ($grant, $authenticatedSupport, $key): string {
                $now = $this->clock->now();
                $row = $this->impersonations->lockActiveGrant(
                    $grant,
                    $authenticatedSupport,
                    $now->modify('+'.Ed25519AssertionIssuer::TTL.' seconds'),
                ) ?? throw IdentityProblems::forCode('invalid_impersonation_grant', 403);

                $ids = [$authenticatedSupport, $row->target_identity_id];
                sort($ids, SORT_STRING);
                $principals = [];
                foreach ($ids as $id) {
                    $principals[$id] = $this->identities->lockActiveById($id);
                }
                $membership = $this->memberships->requireActiveAccount($row->target_identity_id, $row->target_account_id);

                return $this->assertions->issue(
                    $key,
                    $row->target_identity_id,
                    $row->target_account_id,
                    (int) $principals[$row->target_identity_id]->global_revocation_epoch,
                    (int) $membership->account_revocation_epoch,
                    (int) $membership->policy_epoch,
                    $now->getTimestamp(),
                    [
                        'support_identity_id' => $authenticatedSupport,
                        'target_identity_id' => $row->target_identity_id,
                        'support_rev_epoch' => (int) $principals[$authenticatedSupport]->global_revocation_epoch,
                        'impersonation_grant_id' => $row->id,
                    ],
                );
            });
        } finally {
            if (is_string($key['key'] ?? null)) {
                sodium_memzero($key['key']);
            }
        }
    }
}
