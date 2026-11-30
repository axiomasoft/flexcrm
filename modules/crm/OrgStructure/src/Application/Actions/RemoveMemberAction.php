<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\OrgStructure\Application\Ports\CustodyIntentPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\IdentityWireGatewayPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgCachePort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgMemberRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;

final readonly class RemoveMemberAction
{
    public function __construct(
        private OrgTransactionPort $transactions,
        private OrgMemberRepositoryPort $members,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
        private IdentityWireGatewayPort $gateway,
        private CustodyIntentPort $intents,
        private OrgCachePort $cache,
    ) {}

    public static function userStateCacheKey(string $account, string $user): string
    {
        return 't:'.$account.':user:'.$user.':state';
    }

    /** @param array<string, mixed> $claims */
    public function execute(OrgActorContext $actor, string $identity, array $claims, string $operation): void
    {
        if (!$this->transactions->acquireAdvisoryXactLock('org:member-removal:'.$actor->accountId)) {
            throw new HttpProblemException('command_in_progress', 409, true);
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
