<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Services;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlinePort;
use FlexCrm\Modules\Entitlements\Application\Ports\PolicyEpochPublisherPort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotFailurePort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotPolicyPort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotSignerPort;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireIdentity;
use LogicException;
use stdClass;

final readonly class SnapshotLifecycleService
{
    public function __construct(
        private SnapshotRepositoryPort $store,
        private SnapshotPolicyPort $policy,
        private SnapshotSignerPort $signer,
        private PolicyEpochPublisherPort $publisher,
        private SnapshotFailurePort $errors,
    ) {}

    public function read(string $space, string $account, int $minimumEpoch = 1): SignedSnapshot
    {
        return $this->readFresh($space, $account, $minimumEpoch)
            ?? $this->errors->fail('entitlement_snapshot_stale', 503, 'A fresh signed snapshot is unavailable.', true);
    }

    public function readFresh(string $space, string $account, int $minimumEpoch = 1): ?SignedSnapshot
    {
        $tx = $this->store->verifiedTx0();
        $snapshot = $this->store->latest($tx, $space, $account);
        $claims = $snapshot?->claims();
        if ($claims === null || $claims->policy_epoch < $minimumEpoch
            || (new DateTimeImmutable($claims->expires_at))->getTimestamp() < time()) {
            return null;
        }

        return $snapshot;
    }

    /**
     * @template T
     *
     * @param  (Closure(object, Closure(): SignedSnapshot): T)|null  $commit
     * @return ($commit is null ? SignedSnapshot : T)
     */
    public function export(
        AuthorityGrant $grant,
        ?object $deadline = null,
        ?Closure $commit = null,
        ?SnapshotWireIdentity $command = null,
    ): mixed {
        [$tx, $key, $sign] = $this->prepare($grant);
        $epoch = $this->store->nativeEpoch($tx, $grant->spaceId);
        $effectiveAt = $this->store->now($tx);
        $decisions = $this->policy->decisions($tx, $grant, $effectiveAt);
        $this->checkDeadline($deadline);

        return $this->store->transaction($tx, function () use ($tx, $grant, $deadline, $epoch, $effectiveAt, $key, $sign, $decisions, $commit, $command): mixed {
            $this->store->lockAccount($tx, $grant->accountId, $deadline);
            $write = function () use ($tx, $grant, $epoch, $effectiveAt, $key, $sign, $decisions, $deadline, $command): SignedSnapshot {
                if ($this->store->nativeEpoch($tx, $grant->spaceId, lock: true) !== $epoch) {
                    $this->errors->fail('command_in_progress', 409, 'Entitlement policy or signing key changed during evaluation.', true);
                }

                return $this->materialize($tx, $grant, $epoch, $effectiveAt, $key, $sign, $decisions, $deadline, $command);
            };

            return $commit === null ? $write() : $commit($tx, $write);
        });
    }

    /**
     * @template T
     *
     * @param  Closure(object, Closure(): SignedSnapshot): T  $mutation
     * @return T
     */
    public function mutate(
        AuthorityGrant $grant,
        Closure $mutation,
        ?object $deadline = null,
        ?SnapshotWireIdentity $command = null,
    ): mixed {
        [$tx, $key, $sign] = $this->prepare($grant);

        return $this->store->transaction($tx, function () use ($tx, $grant, $key, $sign, $mutation, $deadline, $command): mixed {
            $this->store->lockAccount($tx, $grant->accountId, $deadline);
            $previousEpoch = $this->store->nativeEpoch($tx, $grant->spaceId, lock: true, mutation: true);
            $write = function () use ($tx, $grant, $previousEpoch, $key, $sign, $deadline, $command): SignedSnapshot {
                $epoch = $this->store->nativeEpoch($tx, $grant->spaceId);
                $effectiveAt = $this->store->now($tx);
                $decisions = $this->policy->decisions($tx, $grant, $effectiveAt, $epoch);

                return $this->materialize(
                    $tx, $grant, $epoch, $effectiveAt, $key, $sign, $decisions, $deadline, $command,
                    forceNewEpoch: $epoch !== $previousEpoch,
                );
            };

            return $mutation($tx, $write);
        });
    }

    /** @return array{object, stdClass, Closure} */
    private function prepare(AuthorityGrant $grant): array
    {
        $tx = $this->store->verifiedTx0();
        if ($grant->action !== 'decide' || $grant->serviceContext !== null || $grant->operationKey !== null) {
            throw new LogicException('Snapshot export requires a central role and a verified account-wide read grant.');
        }
        $this->store->assertExportEligible($tx, $grant);
        $key = $this->store->activeKey($tx);

        return [$tx, $key, $this->signer->prepareFromConfig($key->key_id, $key->public_key_hex)];
    }

    /** @param array{array<string, bool>, array<string, string|null>, list<string>} $decisions */
    private function materialize(
        object $tx,
        AuthorityGrant $grant,
        int $epoch,
        DateTimeImmutable $effectiveAt,
        stdClass $key,
        Closure $sign,
        array $decisions,
        ?object $deadline,
        ?SnapshotWireIdentity $command,
        bool $forceNewEpoch = false,
    ): SignedSnapshot {
        if ($this->store->activeKey($tx) != $key) {
            $this->errors->fail('command_in_progress', 409, 'The entitlement signing key changed during evaluation.', true);
        }
        $now = $this->store->now($tx);
        if ($grant->expiresAt <= $now) {
            $this->errors->fail('entitlement_unverifiable', 403, 'Entitlement proof expired before materialization.');
        }
        [$features, $limits, $blocked] = $decisions;
        $policy = $this->policy->policy($tx, $grant, $epoch, $effectiveAt, $features, $limits);
        $current = $this->store->latest($tx, $grant->spaceId, $grant->accountId, includeRevoked: true);
        $claims = $current?->claims();
        $renewal = !$forceNewEpoch && $claims !== null && $claims->policy_digest === $this->signer->policyDigest($policy);
        if ($renewal && (new DateTimeImmutable($claims->expires_at)) >= $now && $claims->key_id === $key->key_id) {
            if ($command !== null) {
                $this->publisher->afterCommit($tx, $this->store->enqueueSnapshot($tx, $grant->spaceId, $current, $blocked, $command));
            }
            $this->checkDeadline($deadline);

            return $current;
        }
        if ($renewal && (new DateTimeImmutable($claims->issued_at))->getTimestamp() >= $now->getTimestamp()) {
            $this->errors->fail('command_in_progress', 409, 'A newer entitlement issue time is required for renewal.', true);
        }
        $accountEpoch = $renewal ? $claims->policy_epoch : $this->store->bump($tx, $grant->spaceId, $grant->accountId);
        $snapshot = $sign($grant->accountId, $accountEpoch, $now, $policy);
        $id = $this->store->persist($tx, $grant->spaceId, $snapshot, $blocked, $command, $renewal);
        $this->checkDeadline($deadline);
        $this->publisher->afterCommit($tx, $id);

        return $snapshot;
    }

    private function checkDeadline(?object $deadline): void
    {
        if ($deadline === null) {
            return;
        }
        if ($deadline instanceof DeadlinePort) {
            $deadline->statementTimeoutMs();

            return;
        }
        $method = [$deadline, 'statementTimeoutMs'];
        if (is_callable($method)) {
            $method();
        }
    }
}
