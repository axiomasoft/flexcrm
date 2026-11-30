<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\CanonicalizerPort;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlinePort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotFailurePort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotWireAuthorityPort;
use FlexCrm\Modules\Entitlements\Application\Ports\VerticalSlotRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Services\SnapshotLifecycleService;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotActionResult;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireIdentity;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireRequestContext;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use stdClass;

final readonly class AssignVerticalSlotAction
{
    public function __construct(
        private TariffCatalog $catalog,
        private SnapshotWireAuthorityPort $authority,
        private SnapshotRepositoryPort $store,
        private SnapshotLifecycleService $snapshots,
        private VerticalSlotRepositoryPort $slots,
        private CanonicalizerPort $jcs,
        private SnapshotFailurePort $errors,
        private string $spaceId,
    ) {}

    public function execute(
        SnapshotWireRequestContext $request,
        stdClass $body,
        SnapshotWireIdentity $command,
        DeadlinePort $deadline,
    ): SnapshotActionResult {
        $effective = $this->validatePayload($body);
        $grant = $this->authorize($request);
        $replay = $this->observeReplay($this->store->verifiedTx0(), $request->accountId, $command);
        if ($replay !== null) {
            return $replay;
        }

        return $this->snapshots->mutate($grant, function (object $tx, Closure $write) use ($request, $command, $grant, $body, $effective): SnapshotActionResult {
            $this->store->assertActiveBinding($tx, $request->accountId, $request->incarnation, lock: true);
            $replay = $this->observeReplay($tx, $request->accountId, $command);
            if ($replay !== null) {
                return $replay;
            }
            $this->authorize($request);
            // Earlier workers could commit the slot intent before signing the response.
            if (!$this->store->hasUnmaterializedWireIntent($tx, $grant->accountId, $command)) {
                $version = $body->action === 'assign' ? $this->authority->purchasedVersion($request, $body->slot) : null;
                if ($body->action === 'assign' && $version === null) {
                    $this->errors->fail('slot_not_purchased', 402, 'The account has no purchased version for the slot.');
                }
                $this->slots->change($tx, $request, $grant, $body->slot, $version, $effective, $command);
            }
            $snapshot = $write();

            return new SnapshotActionResult($snapshot->envelope($this->jcs), (int) $snapshot->claims()->policy_epoch);
        }, $deadline, $command);
    }

    private function validatePayload(stdClass $body): ?DateTimeImmutable
    {
        $fields = array_keys(get_object_vars($body));
        $slot = $body->slot ?? null;
        if (array_diff($fields, ['account_id', 'slot', 'action', 'effective_at']) !== []
            || !is_string($slot) || !$this->catalog->hasVerticalSlot($slot)
            || !in_array($body->action ?? null, ['assign', 'revoke'], true)) {
            $this->errors->fail('validation_failed', 422, 'Invalid entitlement mutation payload.');
        }
        if (!property_exists($body, 'effective_at')) {
            return null;
        }
        $value = $body->effective_at;
        $normalized = is_string($value) ? str_replace('Z', '+00:00', $value) : '';
        $date = str_contains($normalized, "\0") ? false : DateTimeImmutable::createFromFormat(DATE_ATOM, $normalized);
        if ($date === false || $date->format(DATE_ATOM) !== $normalized) {
            $this->errors->fail('validation_failed', 422, 'Invalid entitlement mutation payload.');
        }

        return new DateTimeImmutable($value);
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
