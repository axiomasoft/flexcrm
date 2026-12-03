<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Requests;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use Brick\Math\BigInteger;
use DateTimeImmutable;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepository;
use stdClass;

final readonly class OrgLocalPolicy implements OrgMutationPolicy
{
    public function __construct(
        private OrgDirectoryRepository $directory,
        private Ed25519SnapshotVerifier $snapshots,
    ) {}

    public function preloadKeys(string $account): void
    {
        $this->snapshots->preload($account);
    }

    public function assertHolding(string $account): void
    {
        $snapshot = $this->snapshot($account);
        if (($snapshot['features']['org.holding_mode'] ?? null) !== true) {
            throw OrganizationProblems::fromCode('tariff_feature_disabled', 403);
        }
    }

    public function assertEpochs(OrgActorContext $actor, AccessProof $proof): void
    {
        // Phase 02 admission verifies the principal and active role before the transaction.
        // Here we recheck the tenant-owned policy and hierarchy revisions.
        $row = $this->directory->entitlement($actor->accountId, includeHierarchy: true);
        $claims = $this->verifySnapshot($actor->accountId, $row);
        if ($claims->policy_epoch !== $proof->policyEpoch() || (int) $row->hierarchy_epoch !== $proof->orgEpoch()) {
            throw OrganizationProblems::fromCode('authorization_changed', 409, true);
        }
    }

    public function limit(string $account, string $metric): ?string
    {
        $limits = $this->snapshot($account)['limits'] ?? [];
        if (!array_key_exists($metric, $limits)) {
            throw OrganizationProblems::fromCode('entitlement_snapshot_unavailable', 503, true);
        }
        $value = $limits[$metric];
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $value) !== 1) {
            throw OrganizationProblems::fromCode('entitlement_snapshot_unavailable', 503, true);
        }

        return (string) BigInteger::of($value);
    }

    private function snapshot(string $account): array
    {
        $row = $this->directory->entitlement($account);
        $claims = $this->verifySnapshot($account, $row);

        return ['features' => (array) $claims->features, 'limits' => (array) $claims->limits];
    }

    private function verifySnapshot(string $account, ?stdClass $row): stdClass
    {
        if ($row === null) {
            throw OrganizationProblems::fromCode('entitlement_snapshot_stale', 503, true);
        }
        $claims = $this->snapshots->verifyPreloaded($account, $row->payload_jcs, $row->ed25519_sig, $row->key_id);
        $now = time();
        if ((new DateTimeImmutable($claims->issued_at))->getTimestamp() > $now) {
            throw $this->snapshots->unverifiable($account, 'snapshot_issued_in_future');
        }
        if ((new DateTimeImmutable($claims->expires_at))->getTimestamp() < $now) {
            throw OrganizationProblems::fromCode('entitlement_snapshot_stale', 503, true);
        }

        return $claims;
    }
}
