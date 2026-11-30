<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Snapshot;

use Closure;
use DateTimeImmutable;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSigner;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\PolicyEpochPublisher;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotStore;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\TarifflerSnapshotPolicy;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\PostgresConnection;
use LogicException;
use stdClass;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Storage\CommandJournal;

final readonly class SnapshotExportService
{
    public function __construct(
        private CentralDatabase $database,
        private TarifflerSnapshotPolicy $tariff,
        private SnapshotStore $store,
        private Ed25519SnapshotSigner $signer,
        private PolicyEpochPublisher $publisher,
        private Repository $config,
    ) {}

    public function read(string $space, string $account, int $minimumEpoch = 1): SignedSnapshot
    {
        $db = $this->database->verified();
        $this->requireTx0($db);
        $snapshot = $this->store->latest($db, $space, $account);
        $claims = $snapshot?->claims();
        if ($claims === null || $claims->policy_epoch < $minimumEpoch
            || (new DateTimeImmutable($claims->expires_at))->getTimestamp() < time()) {
            throw new WireError('entitlement_snapshot_stale', 503, 'A fresh signed snapshot is unavailable.', true);
        }

        return $snapshot;
    }

    /**
     * The native batch read owns a repeatable-read transaction. Fence its epoch in Tx1
     * before committing the account epoch, immutable snapshot and publication intent.
     *
     * @template T
     * @param (Closure(PostgresConnection, Closure(): SignedSnapshot): T)|null $commit
     *     Optional host command ledger fence, called in Tx1.
     * @return ($commit is null ? SignedSnapshot : T)
     */
    public function export(
        AuthorityGrant $grant, ?WireDeadlineBudget $deadline = null, ?Closure $commit = null, ?SnapshotWireIdentity $command = null,
    ): mixed {
        [$db, $key, $sign] = $this->prepare($grant);
        $epoch = $this->store->nativeEpoch($db, $grant->spaceId);
        $effectiveAt = CommandJournal::now($db);
        $decisions = $this->tariff->decisions($db, $grant, $effectiveAt);
        $deadline?->statementTimeoutMs();

        return $db->transaction(function () use ($db, $grant, $deadline, $epoch, $effectiveAt, $key, $sign, $decisions, $commit, $command): mixed {
            $this->store->lockAccount($db, $grant->accountId, $deadline);
            $write = function () use ($db, $grant, $epoch, $effectiveAt, $key, $sign, $decisions, $deadline, $command): SignedSnapshot {
                if ($this->store->nativeEpoch($db, $grant->spaceId, lock: true) !== $epoch) {
                    throw new WireError('command_in_progress', 409, 'Entitlement policy or signing key changed during evaluation.', true);
                }

                return $this->materialize($db, $grant, $epoch, $effectiveAt, $key, $sign, $decisions, $deadline, $command);
            };

            return $commit === null ? $write() : $commit($db, $write);
        });
    }

    /**
     * @template T
     * @param Closure(PostgresConnection, Closure(): SignedSnapshot): T $mutation
     * @return T
     */
    public function mutate(
        AuthorityGrant $grant, Closure $mutation, ?WireDeadlineBudget $deadline = null, ?SnapshotWireIdentity $command = null,
    ): mixed {
        [$db, $key, $sign] = $this->prepare($grant);

        return $db->transaction(function () use ($db, $grant, $key, $sign, $mutation, $deadline, $command): mixed {
            $this->store->lockAccount($db, $grant->accountId, $deadline);
            $previousEpoch = $this->store->nativeEpoch($db, $grant->spaceId, lock: true, mutation: true);
            $write = function () use ($db, $grant, $previousEpoch, $key, $sign, $deadline, $command): SignedSnapshot {
                $epoch = $this->store->nativeEpoch($db, $grant->spaceId);
                $effectiveAt = CommandJournal::now($db);
                $decisions = $this->tariff->decisions($db, $grant, $effectiveAt, $epoch);

                return $this->materialize($db, $grant, $epoch, $effectiveAt, $key, $sign, $decisions, $deadline, $command,
                    forceNewEpoch: $epoch !== $previousEpoch);
            };

            return $mutation($db, $write);
        });
    }

    private function prepare(AuthorityGrant $grant): array
    {
        $db = $this->database->verified();
        $this->requireTx0($db);
        if (!in_array($db->getConfig('username'), ['cp_runtime', 'cp_worker'], true) || $grant->action !== DecideAccess::ACTION
            || $grant->serviceContext !== null || $grant->operationKey !== null) {
            throw new LogicException('Snapshot export requires a control-plane role and a verified account-wide read grant.');
        }
        $key = $this->store->activeKey($db);
        $mount = new FileSecrets((string) $this->config->get('tariffler.snapshot_signer.keys_dir', '/run/secrets/control-plane/tariffler-ed25519'));

        return [$db, $key, $this->signer->prepare($mount, $key->key_id, $key->public_key_hex)];
    }

    private function materialize(
        PostgresConnection $db, AuthorityGrant $grant, int $epoch, DateTimeImmutable $effectiveAt, stdClass $key,
        Closure $sign, array $decisions, ?WireDeadlineBudget $deadline, ?SnapshotWireIdentity $command, bool $forceNewEpoch = false,
    ): SignedSnapshot {
        if ($this->store->activeKey($db) != $key) {
            throw new WireError('command_in_progress', 409, 'The entitlement signing key changed during evaluation.', true);
        }
        $now = CommandJournal::now($db);
        if ($grant->expiresAt <= $now) {
            throw new WireError('entitlement_unverifiable', 403, 'Entitlement proof expired before materialization.');
        }
        [$features, $limits, $blocked] = $decisions;
        $policy = $this->tariff->policy($db, $grant, $epoch, $effectiveAt, $features, $limits);
        $current = $this->store->latest($db, $grant->spaceId, $grant->accountId, includeRevoked: true);
        $claims = $current?->claims();
        $renewal = !$forceNewEpoch && $claims !== null && $claims->policy_digest === $this->signer->policyDigest($policy);
        if ($renewal && (new DateTimeImmutable($claims->expires_at)) >= $now && $claims->key_id === $key->key_id) {
            if ($command !== null) {
                $this->publisher->afterCommit($db, $this->store->enqueueSnapshot($db, $current, $blocked, $command));
            }
            $deadline?->statementTimeoutMs();

            return $current;
        }
        if ($renewal && (new DateTimeImmutable($claims->issued_at))->getTimestamp() >= $now->getTimestamp()) {
            throw new WireError('command_in_progress', 409, 'A newer entitlement issue time is required for renewal.', true);
        }
        $accountEpoch = $renewal ? $claims->policy_epoch : $this->store->bump($db, $grant->spaceId, $grant->accountId);
        $snapshot = $sign($grant->accountId, $accountEpoch, $now, $policy);
        $id = $this->store->persist($db, $grant->spaceId, $snapshot, $blocked, $command, $renewal);
        $deadline?->statementTimeoutMs();
        $this->publisher->afterCommit($db, $id);

        return $snapshot;
    }

    private function requireTx0(PostgresConnection $db): void
    {
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('Entitlement export requires Tx0.');
        }
    }
}
