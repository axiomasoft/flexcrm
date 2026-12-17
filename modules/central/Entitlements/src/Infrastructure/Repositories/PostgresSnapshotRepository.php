<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Repositories;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotRepository;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireIdentity;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use LogicException;
use stdClass;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Storage\CommandJournal;

final readonly class PostgresSnapshotRepository implements SnapshotRepository
{
    public function __construct(
        private CentralDatabase $database,
        private SnapshotStore $store,
    ) {}

    public function verifiedTx0(): object
    {
        $db = $this->database->verifiedControlPlane();
        if ($db !== CentralConnection::database()) {
            throw new LogicException('Snapshot export requires the verified Tariffler connection.');
        }
        if (TransactionState::isOpen($db)) {
            throw new LogicException('Entitlement export requires Tx0.');
        }

        return $db;
    }

    public function assertExportEligible(object $tx, AuthorityGrant $grant): void
    {
        $db = $this->connection($tx);
        if (!in_array($db->getConfig('username'), ['cp_runtime', 'cp_worker'], true)
            || $grant->action !== DecideAccess::ACTION
            || $grant->serviceContext !== null
            || $grant->operationKey !== null) {
            throw new LogicException('Snapshot export requires a central role and a verified account-wide read grant.');
        }
    }

    public function transaction(object $tx, Closure $work): mixed
    {
        return $this->connection($tx)->transaction($work);
    }

    public function activeKey(object $tx): stdClass
    {
        return $this->store->activeKey($this->connection($tx));
    }

    public function nativeEpoch(object $tx, string $space, bool $lock = false, bool $mutation = false): int
    {
        return $this->store->nativeEpoch($this->connection($tx), $space, $lock, $mutation);
    }

    public function latest(object $tx, string $space, string $account, bool $includeRevoked = false): ?SignedSnapshot
    {
        return $this->store->latest($this->connection($tx), $space, $account, $includeRevoked);
    }

    public function lockAccount(object $tx, string $account, ?object $deadline): void
    {
        if ($deadline !== null && !$deadline instanceof DeadlineClock && !$deadline instanceof WireDeadlineBudget) {
            throw new LogicException('Unsupported deadline budget instance.');
        }
        $this->store->lockAccount($this->connection($tx), $account, $deadline);
    }

    public function bump(object $tx, string $space, string $account): int
    {
        return $this->store->bump($this->connection($tx), $space, $account);
    }

    public function persist(
        object $tx,
        string $space,
        SignedSnapshot $snapshot,
        array $blocked,
        ?SnapshotWireIdentity $command,
        bool $renewal = false,
    ): string {
        return $this->store->persist($this->connection($tx), $space, $snapshot, $blocked, $command, $renewal);
    }

    public function enqueueSnapshot(
        object $tx,
        string $space,
        SignedSnapshot $snapshot,
        array $blocked,
        ?SnapshotWireIdentity $command,
    ): string {
        return $this->store->enqueueSnapshot($this->connection($tx), $snapshot, $blocked, $command, $space);
    }

    public function assertActiveBinding(object $tx, string $accountId, string $incarnation, bool $lock = false): void
    {
        $this->store->assertActiveAccountRoute($this->connection($tx), $accountId, $incarnation, $lock);
    }

    public function findWireReplayEnvelope(object $tx, string $accountId, SnapshotWireIdentity $command): ?string
    {
        $intent = $this->store->wireIntent($this->connection($tx), $accountId, $command);

        return $intent === null ? null : (string) $intent->snapshot;
    }

    public function hasUnmaterializedWireIntent(object $tx, string $accountId, SnapshotWireIdentity $command): bool
    {
        return $this->store->wireIntent($this->connection($tx), $accountId, $command, materialized: false) !== null;
    }

    public function now(object $tx): DateTimeImmutable
    {
        return CommandJournal::now($this->connection($tx));
    }

    private function connection(object $tx): PostgresConnection
    {
        if (!$tx instanceof PostgresConnection) {
            throw new LogicException('Snapshot repository requires a PostgreSQL connection.');
        }

        return $tx;
    }
}
