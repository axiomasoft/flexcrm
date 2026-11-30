<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Intent\IntentRecord;
use FlexChassis\Outbox\Intent\IntentWorker;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Domain\OrgDomainEvent;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;

final readonly class MemberRemovalService
{
    public function __construct(
        private OrgTransactionPort $transactions,
        private PgConnectionResolver $connections,
        private OrgOutboxPort $outbox,
        private UuidGeneratorPort $uuids,
        private ControlPlaneIdentityWireClient $wire,
        private CacheFactory $caches,
        private Application $app,
    ) {}

    public static function userStateCacheKey(string $account, string $user): string
    {
        return 't:'.$account.':user:'.$user.':state';
    }

    public function remove(OrgActorContext $actor, string $identity, array $claims, string $operation): void
    {
        $db = $this->connections->connection();
        if (!$this->transactions->acquireAdvisoryXactLock('org:member-removal:'.$actor->accountId)) {
            throw new WireError('command_in_progress', 409, 'A member removal is already in progress.', true);
        }
        $target = $db->table('org.org_users as entry')->where('entry.id', $identity)->whereNull('entry.deleted_at')
            ->whereExists(static fn ($membership) => $membership->from('org.org_company_members as member')
                ->whereColumn('member.user_id', 'entry.id')->where('member.company_id', $actor->companyId)->whereNull('member.deleted_at'))
            ->lockForUpdate()->first(['entry.status', 'entry.revocation_epoch', 'entry.is_company_owner', 'entry.seat_allocation_ref']);
        if ($target === null) {
            throw new WireError('resource_not_found', 404, 'This member is unavailable.');
        }
        if ($target->status === 'removed') {
            return;
        }
        if ($target->is_company_owner) {
            throw new WireError('owner_membership_change_forbidden', 403, 'Company ownership must be transferred before account removal.');
        }
        $sequence = (int) $target->revocation_epoch + 1;
        $updated = $db->table('org.org_users')->where('id', $identity)->update([
            'status' => 'removed', 'seat_state' => 'deactivated', 'revocation_epoch' => $sequence,
            'updated_at' => $db->raw('pg_catalog.clock_timestamp()'),
        ]);
        if ($updated !== 1) {
            throw new WireError('tenant_authority_unavailable', 503, 'The local membership change could not be committed.', true);
        }

        $this->outbox->publish($actor, new OrgDomainEvent($this->uuids->nextUuidV7(), 'org.user.deactivated',
            new DateTimeImmutable(), 'org:user:'.$identity,
            ['user_id' => $identity, 'company_id' => $actor->companyId, 'status' => 'removed']), $sequence, $sequence, $actor->companyId);
        $worker = new IntentWorker($this->wire, rejectFloats: true);
        $revoke = ['identity_id' => $identity, 'reason' => 'member_removed', 'revoked_by_identity_id' => $actor->actorId];
        $seat = ['account_id' => $actor->accountId, 'seat_holder_id' => $identity, 'metric_key' => 'org.seats.max'];
        if ($target->seat_allocation_ref !== null) {
            $seat['allocation_ref'] = $target->seat_allocation_ref;
        }
        $membershipIntent = $worker->enqueue($db, $actor->accountId, $actor->companyId, 'cp.identity.revoke_membership',
            $operation.':revoke', ['context' => $claims, 'input' => $revoke]);
        $seatIntent = $worker->enqueue($db, $actor->accountId, $actor->companyId, 'cp.quotas.release_seat',
            $operation.':release', ['context' => $claims, 'input' => $seat]);

        $this->transactions->afterCommit(function () use ($actor, $identity, $membershipIntent, $seatIntent): void {
            try {
                $this->caches->store('tenant')->forget(self::userStateCacheKey($actor->accountId, $identity));
            } catch (\Throwable $error) {
                report($error);
            }
            $this->app->terminating(function () use ($membershipIntent, $seatIntent, $actor): void {
                if ($this->hint($membershipIntent, $actor->traceparent)) {
                    $this->hint($seatIntent, $actor->traceparent);
                }
            });
        });
    }

    public function reconcile(OrgActorContext $actor, ?string $limit): array
    {
        if (!$this->transactions->acquireAdvisoryXactLock('org:member-removal:'.$actor->accountId)) {
            throw new WireError('command_in_progress', 409, 'Seat changes are already in progress.', true);
        }
        $db = $this->connections->connection();
        // The counter is exact. Owners consume protected slots before other active members.
        $owners = $db->table('org.org_users')->whereNull('deleted_at')->where('status', 'active')->where('is_company_owner', true)->count();
        $available = $limit === null ? null : BigInteger::of($limit)->minus($owners);
        $users = $db->table('org.org_users')->whereNull('deleted_at')->where('status', 'active')->where('is_company_owner', false)
            ->orderBy('created_at')->orderBy('id')->lockForUpdate()->get(['id', 'seat_state']);
        $frozen = 0;
        $activated = 0;
        foreach ($users as $index => $user) {
            $freeze = $available !== null && $available->isLessThanOrEqualTo($index);
            $status = $freeze ? 'frozen_over_quota' : 'active';
            if ($status === $user->seat_state) {
                continue;
            }
            $db->table('org.org_users')->where('id', $user->id)->update([
                'seat_state' => $status,
                'seat_frozen_at' => $freeze ? $db->raw('pg_catalog.clock_timestamp()') : null,
            ]);
            $frozen += (int) $freeze;
            $activated += (int) !$freeze;
        }

        return ['frozen' => $frozen, 'unfrozen' => $activated];
    }

    private function hint(IntentRecord $intent, ?string $trace): bool
    {
        try {
            $receipt = $this->wire->dispatch(new RemoteCustodyRequest(
                $intent->accountId, $intent->scopeId, $intent->intentKind, $intent->idempotencyKey, $intent->operationId,
                $intent->inputDigest, $intent->canonicalPayloadJson, $trace,
            ));

            return $receipt->result->outcome === WireOutcome::Applied;
        } catch (\Throwable $error) {
            report($error);

            return false;
        }
    }
}
