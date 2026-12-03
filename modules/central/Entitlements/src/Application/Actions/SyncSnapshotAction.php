<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use Closure;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\JsonCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotFailureRecorder;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotRepository;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotWireAuthority;
use FlexCrm\Modules\Entitlements\Application\Services\SnapshotLifecycleService;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotActionResult;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireIdentity;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireRequestContext;
use stdClass;

final readonly class SyncSnapshotAction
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
        stdClass $body,
        SnapshotWireIdentity $command,
        DeadlineClock $deadline,
    ): SnapshotActionResult {
        $fields = array_keys(get_object_vars($body));
        if (count($fields) !== 2 || !is_string($body->reason ?? null) || trim($body->reason) === '' || strlen($body->reason) > 200) {
            $this->errors->fail('validation_failed', 422, 'Invalid entitlement mutation payload.');
        }

        $grant = $this->authorize($request);
        $replay = $this->observeReplay($this->store->verifiedTx0(), $request->accountId, $command);
        if ($replay !== null) {
            return $replay;
        }

        return $this->snapshots->export($grant, $deadline, function (object $tx, Closure $write) use ($request, $command): SnapshotActionResult {
            $this->store->assertActiveBinding($tx, $request->accountId, $request->incarnation, lock: true);
            $replay = $this->observeReplay($tx, $request->accountId, $command);
            if ($replay !== null) {
                return $replay;
            }
            $this->authorize($request);
            $snapshot = $write();

            return new SnapshotActionResult($snapshot->envelope($this->jcs), (int) $snapshot->claims()->policy_epoch);
        }, $command);
    }

    private function authorize(SnapshotWireRequestContext $request): AuthorityGrant
    {
        $grant = $this->authority->authorize($request);
        if ($grant->spaceId !== $this->spaceId || $grant->accountId !== $request->accountId || $grant->expiresAt->getTimestamp() <= time()) {
            $this->errors->fail('entitlement_unverifiable', 403, 'Entitlement authority does not match the Wire account.');
        }

        return $grant;
    }

    private function observeReplay(object $tx, string $accountId, SnapshotWireIdentity $command): ?SnapshotActionResult
    {
        $envelope = $this->store->findWireReplayEnvelope($tx, $accountId, $command);
        if ($envelope === null) {
            return null;
        }
        $data = json_decode($envelope, false, flags: JSON_THROW_ON_ERROR);

        return new SnapshotActionResult($envelope, (int) $data->policy_epoch, replayed: true);
    }
}
