<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\ImpersonationRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\MembershipRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Domain\Identifier;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;

final readonly class GrantImpersonationAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private MembershipRepositoryPort $memberships,
        private ImpersonationRepositoryPort $impersonations,
        private ClockPort $clock,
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
            throw new IdentityProblem('invalid_impersonation_grant', 422);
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
