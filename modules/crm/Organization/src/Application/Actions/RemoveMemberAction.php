<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use DateTimeImmutable;
use FlexCrm\Modules\Organization\Application\Ports\CustodyIntentStore;
use FlexCrm\Modules\Organization\Application\Ports\IdentityWireGateway;
use FlexCrm\Modules\Organization\Application\Ports\OrgCache;
use FlexCrm\Modules\Organization\Application\Ports\OrgMemberRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Domain\OrgDomainEvent;

final readonly class RemoveMemberAction
{
    public function __construct(
        private OrgTransaction $transactions,
        private OrgMemberRepository $members,
        private OrgOutbox $outbox,
        private UuidGenerator $uuids,
        private IdentityWireGateway $gateway,
        private CustodyIntentStore $intents,
        private OrgCache $cache,
    ) {}

    public static function userStateCacheKey(string $account, string $user): string
    {
        return 't:'.$account.':user:'.$user.':state';
    }

    /** @param array<string, mixed> $claims */
    public function execute(OrgActorContext $actor, string $identity, array $claims, string $operation): void
    {
        if (!$this->transactions->acquireAdvisoryXactLock('org:member-removal:'.$actor->accountId)) {
            throw OrganizationProblems::fromCode('command_in_progress', 409, true);
        }

        $outcome = $this->members->removeMember($actor->companyId, $identity);
        if (!$outcome['removed']) {
            return;
        }

        $sequence = $outcome['revocation_epoch'];
        $this->outbox->publish(
            $actor,
            new OrgDomainEvent(
                $this->uuids->nextUuidV7(),
                'org.user.deactivated',
                new DateTimeImmutable(),
                'org:user:'.$identity,
                ['user_id' => $identity, 'company_id' => $actor->companyId, 'status' => 'removed'],
            ),
            $sequence,
            $sequence,
            $actor->companyId,
        );

        $revoke = ['identity_id' => $identity, 'reason' => 'member_removed', 'revoked_by_identity_id' => $actor->actorId];
        $seat = ['account_id' => $actor->accountId, 'seat_holder_id' => $identity, 'metric_key' => 'org.seats.max'];
        if ($outcome['seat_allocation_ref'] !== null) {
            $seat['allocation_ref'] = $outcome['seat_allocation_ref'];
        }

        $membershipIntent = $this->intents->enqueue(
            $actor->accountId, $actor->companyId, 'cp.identity.revoke_membership',
            $operation.':revoke', ['context' => $claims, 'input' => $revoke],
        );
        $seatIntent = $this->intents->enqueue(
            $actor->accountId, $actor->companyId, 'cp.quotas.release_seat',
            $operation.':release', ['context' => $claims, 'input' => $seat],
        );

        $this->transactions->afterCommit(function () use ($actor, $identity, $membershipIntent, $seatIntent): void {
            $this->cache->forgetSafely(self::userStateCacheKey($actor->accountId, $identity));
            $this->intents->schedulePostResponse(function () use ($membershipIntent, $seatIntent, $actor): void {
                if ($this->gateway->dispatchIntentHint($membershipIntent, $actor->traceparent)) {
                    $this->gateway->dispatchIntentHint($seatIntent, $actor->traceparent);
                }
            });
        });
    }
}
