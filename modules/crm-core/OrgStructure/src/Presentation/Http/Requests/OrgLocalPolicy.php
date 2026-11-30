<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Requests;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use stdClass;

final readonly class OrgLocalPolicy implements OrgMutationPolicy
{
    public function __construct(
        private PgConnectionResolver $connections,
        private Ed25519SnapshotVerifier $snapshots,
    ) {}

    public function assertHolding(string $account): void
    {
        $snapshot = $this->snapshot($account);
        if (($snapshot['features']['org.holding_mode'] ?? null) !== true) {
            throw new OrgProblem('tariff_feature_disabled', 403);
        }
    }

    public function assertEpochs(OrgActorContext $actor, OrgAccessProof $proof): void
    {
        // Phase 02 admission verifies the principal and active role before the transaction.
        // Here we recheck the tenant-owned policy and hierarchy revisions.
        $row = $this->connections->connection()->selectOne(
            'SELECT e.payload_jcs, e.ed25519_sig, e.key_id, t.hierarchy_epoch
               FROM org.org_entitlement_cache e CROSS JOIN org.org_tree_meta t
              WHERE e.id = 1 AND e.account_id = ? AND t.id = 1',
            [$actor->accountId],
            false,
        );
        $claims = $this->verifySnapshot($actor->accountId, $row);
        if ($claims->policy_epoch !== $proof->policyEpoch || (int) $row->hierarchy_epoch !== $proof->orgEpoch) {
            throw new OrgProblem('authorization_changed', 409, true);
        }
    }

    public function limit(string $account, string $metric): ?string
    {
        $limits = $this->snapshot($account)['limits'] ?? [];
        if (!array_key_exists($metric, $limits)) {
            throw new OrgProblem('entitlement_snapshot_unavailable', 503, true);
        }
        $value = $limits[$metric];
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $value) !== 1) {
            throw new OrgProblem('entitlement_snapshot_unavailable', 503, true);
        }

        return (string) BigInteger::of($value);
    }

    private function snapshot(string $account): array
    {
        $row = $this->connections->connection()->table('org.org_entitlement_cache')->where('id', 1)
            ->where('account_id', $account)->first(['payload_jcs', 'key_id', 'ed25519_sig']);
        $claims = $this->verifySnapshot($account, $row);

        return ['features' => (array) $claims->features, 'limits' => (array) $claims->limits];
    }

    private function verifySnapshot(string $account, ?stdClass $row): stdClass
    {
        if ($row === null) {
            throw new OrgProblem('entitlement_snapshot_stale', 503, true);
        }
        $claims = $this->snapshots->verify($account, $row->payload_jcs, $row->ed25519_sig, $row->key_id);
        $now = time();
        if ((new DateTimeImmutable($claims->issued_at))->getTimestamp() > $now) {
            throw $this->snapshots->unverifiable($account, 'snapshot_issued_in_future');
        }
        if ((new DateTimeImmutable($claims->expires_at))->getTimestamp() < $now) {
            throw new OrgProblem('entitlement_snapshot_stale', 503, true);
        }

        return $claims;
    }
}
