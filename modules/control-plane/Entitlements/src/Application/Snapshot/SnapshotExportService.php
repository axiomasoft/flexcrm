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
        $db = $this->database->verified();
        $this->requireTx0($db);
        if ($db->getConfig('username') !== 'cp_worker' || $grant->action !== DecideAccess::ACTION
            || $grant->serviceContext !== null || $grant->operationKey !== null) {
            throw new LogicException('Snapshot export requires a worker and a verified account-wide read grant.');
        }
        $key = $this->store->activeKey($db);
        $mount = new FileSecrets((string) $this->config->get('tariffler.snapshot_signer.keys_dir', '/run/secrets/control-plane/tariffler-ed25519'));
        $sign = $this->signer->prepare($mount, $key->key_id, $key->public_key_hex);
        $epoch = $this->store->nativeEpoch($db, $grant->spaceId);
        [$features, $limits, $blocked] = $this->tariff->decisions($db, $grant);
        $deadline?->statementTimeoutMs();

        return $db->transaction(function () use ($db, $grant, $deadline, $epoch, $key, $sign, $features, $limits, $blocked, $commit, $command): mixed {
            $this->store->lockAccount($db, $grant->accountId, $deadline);
            $write = function () use ($db, $grant, $epoch, $key, $sign, $features, $limits, $blocked, $deadline, $command): SignedSnapshot {
                if ($this->store->nativeEpoch($db, $grant->spaceId, lock: true) !== $epoch
                    || $this->store->activeKey($db) != $key) {
                    throw new WireError('command_in_progress', 409, 'Entitlement policy or signing key changed during evaluation.', true);
                }
                $now = CommandJournal::now($db);
                if ($grant->expiresAt <= $now) {
                    throw new WireError('entitlement_unverifiable', 403, 'Entitlement proof expired before materialization.');
                }
                $policy = $this->tariff->policy($db, $grant, $epoch, $now, $features, $limits);
                $accountEpoch = $this->store->bump($db, $grant->spaceId, $grant->accountId);
                $snapshot = $sign($grant->accountId, $accountEpoch, $now, $policy);
                $id = $this->store->persist($db, $grant->spaceId, $snapshot, $blocked, $command);
                $deadline?->statementTimeoutMs();
                $this->publisher->afterCommit($db, $id);

                return $snapshot;
            };

            return $commit === null ? $write() : $commit($db, $write);
        });
    }

    private function requireTx0(PostgresConnection $db): void
    {
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('Entitlement export requires Tx0.');
        }
    }
}
