<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\ImpersonationRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Domain\Identifier;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;

final readonly class GrantImpersonationAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private MembershipRepository $memberships,
        private ImpersonationRepository $impersonations,
        private Clock $clock,
    ) {}

    /** Called by the support authority with separately authenticated support and approver IDs. */
    public function execute(
        string $support,
        string $approver,
        string $target,
        string $account,
        string $ticket,
        string $reason,
        int $ttl,
    ): string {
        if ($support === $approver || $support === $target || $approver === $target || $ttl < 1 || $ttl > 14400
            || !Identifier::valid($support) || !Identifier::valid($approver) || !Identifier::valid($target) || !Identifier::valid($account)
            || trim($ticket) === '' || trim($reason) === '') {
            throw IdentityProblems::forCode('invalid_impersonation_grant', 422);
        }

        return $this->transactions->transaction(function () use ($support, $approver, $target, $account, $ticket, $reason, $ttl): string {
            $this->transactions->pinScope(account: $account, actor: $support);
            $ids = [$support, $approver, $target];
            sort($ids, SORT_STRING);
            foreach ($ids as $id) {
                $this->identities->lockActiveById($id);
            }
            $this->memberships->requireActiveAccount($target, $account);
            $now = $this->clock->now();

            return $this->impersonations->createGrant(
                $support,
                $approver,
                $target,
                $account,
                $ticket,
                $reason,
                $now,
                $now->modify('+'.$ttl.' seconds'),
            );
        });
    }
}
