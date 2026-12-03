<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\JsonCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotFailureRecorder;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotRepository;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotWireAuthority;
use FlexCrm\Modules\Entitlements\Application\Services\SnapshotLifecycleService;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotActionResult;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireRequestContext;
use stdClass;

final readonly class ExportSnapshotAction
{
    public function __construct(
        private SnapshotWireAuthority $authority,
        private SnapshotRepository $store,
        private SnapshotLifecycleService $snapshots,
        private JsonCanonicalizer $jcs,
        private SnapshotFailureRecorder $errors,
        private string $spaceId,
    ) {}

    public function execute(
        SnapshotWireRequestContext $request,
        stdClass $payloadObject,
        mixed $queryMinEpoch,
        DeadlineClock $deadline,
    ): SnapshotActionResult {
        $payload = get_object_vars($payloadObject);
        $minimum = $payload['min_epoch'] ?? 1;
        if (array_diff(array_keys($payload), ['min_epoch']) !== [] || !is_int($minimum) || $minimum < 1
            || ($queryMinEpoch !== null && (!is_string($queryMinEpoch) || preg_match('/\A[1-9][0-9]{0,15}\z/', $queryMinEpoch) !== 1))
            || max($minimum, (int) $queryMinEpoch) > 9_007_199_254_740_991) {
            $this->errors->fail('validation_failed', 422, 'Invalid entitlement epoch filter.');
        }

        $grant = $this->authorize($request);
        $minimum = max($minimum, (int) $queryMinEpoch, $request->policyEpoch);
        $account = $grant->accountId;

        $snapshot = $this->snapshots->readFresh($this->spaceId, $account);
        if ($snapshot === null) {
            $snapshot = $this->snapshots->export($grant, $deadline, function (object $tx, Closure $write) use ($request, $account): SignedSnapshot {
                $this->store->assertActiveBinding($tx, $request->accountId, $request->incarnation, lock: true);
                $current = $this->store->latest($tx, $this->spaceId, $account);
                if ($current !== null && (new DateTimeImmutable($current->claims()->expires_at))->getTimestamp() >= time()) {
                    return $current;
                }

                return $write();
            });
        }

        $claims = $snapshot->claims();
        if ($claims->policy_epoch < $minimum) {
            $this->errors->fail('entitlement_snapshot_stale', 503, 'The required entitlement epoch is unavailable.', true);
        }

        return new SnapshotActionResult($snapshot->envelope($this->jcs), (int) $claims->policy_epoch);
    }

    private function authorize(SnapshotWireRequestContext $request): AuthorityGrant
    {
        $grant = $this->authority->authorize($request);
        if ($grant->spaceId !== $this->spaceId || $grant->accountId !== $request->accountId || $grant->expiresAt->getTimestamp() <= time()) {
            $this->errors->fail('entitlement_unverifiable', 403, 'Entitlement authority does not match the Wire account.');
        }

        return $grant;
    }
}
