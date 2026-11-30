<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireIdentity;
use stdClass;

interface SnapshotRepositoryPort
{
    public function verifiedTx0(): object;

    public function assertExportEligible(object $tx, AuthorityGrant $grant): void;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function transaction(object $tx, Closure $work): mixed;

    public function activeKey(object $tx): stdClass;

    public function nativeEpoch(object $tx, string $space, bool $lock = false, bool $mutation = false): int;

    public function latest(object $tx, string $space, string $account, bool $includeRevoked = false): ?SignedSnapshot;

    public function lockAccount(object $tx, string $account, ?object $deadline): void;

    public function bump(object $tx, string $space, string $account): int;

    /** @param list<string> $blocked */
    public function persist(
        object $tx,
        string $space,
        SignedSnapshot $snapshot,
        array $blocked,
        ?SnapshotWireIdentity $command,
        bool $renewal = false,
    ): string;

    /** @param list<string> $blocked */
    public function enqueueSnapshot(
        object $tx,
        string $space,
        SignedSnapshot $snapshot,
        array $blocked,
        ?SnapshotWireIdentity $command,
    ): string;

    public function assertActiveBinding(object $tx, string $accountId, string $incarnation, bool $lock = false): void;

    public function findWireReplayEnvelope(object $tx, string $accountId, SnapshotWireIdentity $command): ?string;

    public function hasUnmaterializedWireIntent(object $tx, string $accountId, SnapshotWireIdentity $command): bool;

    public function now(object $tx): DateTimeImmutable;
}
