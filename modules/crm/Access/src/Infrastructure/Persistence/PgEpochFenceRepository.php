<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `access.acc_account_epochs`, `access.acc_subject_epochs`,
 * and `access.verify_epoch_fence_v1` (`ADR-N16`, `S07`, `S08`, `S11`).
 * Uses positional `?` placeholders exclusively.
 *
 * @phpstan-import-type EpochVectorRecord from EpochFenceRepository
 * @phpstan-import-type EpochFenceVerification from EpochFenceRepository
 */
final readonly class PgEpochFenceRepository implements EpochFenceRepository
{
    /**
     * @param ConnectionInterface|Closure(): ConnectionInterface $database
     */
    public function __construct(
        private ConnectionInterface|Closure $database,
    ) {}

    public function readVector(string $accountId, string $actorId): ?array
    {
        $row = $this->connection()->selectOne(<<<'SQL'
            SELECT ae.policy_epoch, ae.catalog_hash,
                   se.rev_epoch, se.role_epoch, se.app_seat_epoch
              FROM access.acc_account_epochs ae
              JOIN access.acc_subject_epochs se
                ON se.account_id = ae.account_id
             WHERE ae.account_id = ?::uuid
               AND se.actor_id = ?::uuid
            SQL, [$accountId, $actorId], false);

        if ($row === null) {
            return null;
        }

        return [
            'rev_epoch' => (int) $row->rev_epoch,
            'policy_epoch' => (int) $row->policy_epoch,
            'role_epoch' => (int) $row->role_epoch,
            'app_seat_epoch' => (int) $row->app_seat_epoch,
            'catalog_hash' => trim((string) $row->catalog_hash),
        ];
    }

    public function verifyEpochFence(
        string $accountId,
        string $companyId,
        string $actorId,
        ?string $activeRoleId,
        int $revEpoch,
        int $policyEpoch,
        int $roleEpoch,
        int $appSeatEpoch,
        ?string $sessionId = null,
    ): array {
        $db = $this->connection();

        if ($sessionId !== null && $sessionId !== '') {
            $row = $db->selectOne(<<<'SQL'
                SELECT fence_ok, stale_dimension,
                       actual_rev_epoch, actual_policy_epoch,
                       actual_role_epoch, actual_app_seat_epoch
                  FROM access.verify_epoch_fence_v1(
                      ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                      ?::bigint, ?::bigint, ?::bigint, ?::bigint
                  )
                SQL, [
                $accountId,
                $sessionId,
                $companyId,
                $actorId,
                $activeRoleId,
                $revEpoch,
                $policyEpoch,
                $roleEpoch,
                $appSeatEpoch,
            ], false);

            if ($row === null) {
                return [
                    'matched' => false,
                    'actual_rev' => 0,
                    'actual_policy' => 0,
                    'actual_role' => 0,
                    'actual_app_seat' => 0,
                    'actual_role_id' => null,
                    'stale_dimension' => 'missing_epoch_fence',
                ];
            }

            return [
                'matched' => (bool) $row->fence_ok,
                'actual_rev' => (int) $row->actual_rev_epoch,
                'actual_policy' => (int) $row->actual_policy_epoch,
                'actual_role' => (int) $row->actual_role_epoch,
                'actual_app_seat' => (int) $row->actual_app_seat_epoch,
                'actual_role_id' => $activeRoleId,
                'stale_dimension' => $row->stale_dimension === null ? null : (string) $row->stale_dimension,
            ];
        }

        $row = $db->selectOne(<<<'SQL'
            SELECT matched, actual_rev, actual_policy, actual_role, actual_app_seat, actual_role_id
              FROM access.verify_epoch_fence_v1(
                  ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                  ?::bigint, ?::bigint, ?::bigint, ?::bigint
              )
            SQL, [
            $accountId,
            $companyId,
            $actorId,
            $activeRoleId,
            $revEpoch,
            $policyEpoch,
            $roleEpoch,
            $appSeatEpoch,
        ], false);

        if ($row === null) {
            return [
                'matched' => false,
                'actual_rev' => 0,
                'actual_policy' => 0,
                'actual_role' => 0,
                'actual_app_seat' => 0,
                'actual_role_id' => null,
                'stale_dimension' => 'missing_epoch_fence',
            ];
        }

        $matched = (bool) $row->matched;
        $actualRev = (int) $row->actual_rev;
        $actualPolicy = (int) $row->actual_policy;
        $actualRole = (int) $row->actual_role;
        $actualSeat = (int) $row->actual_app_seat;
        $actualRoleId = $row->actual_role_id === null ? null : (string) $row->actual_role_id;

        $staleDimension = null;
        if (!$matched) {
            $staleDimension = match (true) {
                $actualRev === 0 || $actualPolicy === 0 || $actualRole === 0 || $actualSeat === 0 => 'missing_epoch_fence',
                $actualRev !== $revEpoch => 'rev_epoch',
                $actualPolicy !== $policyEpoch => 'policy_epoch',
                $actualRole !== $roleEpoch || $actualRoleId !== $activeRoleId => 'role_epoch',
                $actualSeat !== $appSeatEpoch => 'app_seat_epoch',
                default => 'epoch_mismatch',
            };
        }

        return [
            'matched' => $matched,
            'actual_rev' => $actualRev,
            'actual_policy' => $actualPolicy,
            'actual_role' => $actualRole,
            'actual_app_seat' => $actualSeat,
            'actual_role_id' => $actualRoleId,
            'stale_dimension' => $staleDimension,
        ];
    }

    public function ensureAccountEpoch(string $accountId, string $catalogHash): void
    {
        $this->connection()->statement(<<<'SQL'
            INSERT INTO access.acc_account_epochs (account_id, policy_epoch, catalog_hash, updated_at)
            VALUES (?::uuid, 1, ?, pg_catalog.clock_timestamp())
            ON CONFLICT (account_id) DO NOTHING
            SQL, [$accountId, substr($catalogHash, 0, 16)]);
    }

    public function ensureSubjectEpoch(string $accountId, string $actorId): void
    {
        $this->connection()->statement(<<<'SQL'
            INSERT INTO access.acc_subject_epochs (account_id, actor_id, rev_epoch, role_epoch, app_seat_epoch, updated_at)
            VALUES (?::uuid, ?::uuid, 1, 1, 1, pg_catalog.clock_timestamp())
            ON CONFLICT (account_id, actor_id) DO NOTHING
            SQL, [$accountId, $actorId]);
    }

    public function bumpPolicyEpoch(string $accountId, ?string $catalogHash = null): int
    {
        $hash = $catalogHash !== null ? substr($catalogHash, 0, 16) : null;
        $row = $this->connection()->selectOne(<<<'SQL'
            INSERT INTO access.acc_account_epochs (account_id, policy_epoch, catalog_hash, updated_at)
            VALUES (?::uuid, 2, COALESCE(?, '0000000000000000'), pg_catalog.clock_timestamp())
            ON CONFLICT (account_id) DO UPDATE SET
                policy_epoch = access.acc_account_epochs.policy_epoch + 1,
                catalog_hash = COALESCE(?, access.acc_account_epochs.catalog_hash),
                updated_at = pg_catalog.clock_timestamp()
            RETURNING policy_epoch
            SQL, [$accountId, $hash, $hash], false);

        return $row === null ? 1 : (int) $row->policy_epoch;
    }

    public function bumpRevEpoch(string $accountId, string $actorId): int
    {
        return $this->bumpSubjectColumn($accountId, $actorId, 'rev_epoch');
    }

    public function bumpRoleEpoch(string $accountId, string $actorId): int
    {
        return $this->bumpSubjectColumn($accountId, $actorId, 'role_epoch');
    }

    public function bumpAppSeatEpoch(string $accountId, string $actorId): int
    {
        return $this->bumpSubjectColumn($accountId, $actorId, 'app_seat_epoch');
    }

    private function bumpSubjectColumn(string $accountId, string $actorId, string $column): int
    {
        $sql = match ($column) {
            'rev_epoch' => <<<'SQL'
                INSERT INTO access.acc_subject_epochs (account_id, actor_id, rev_epoch, role_epoch, app_seat_epoch, updated_at)
                VALUES (?::uuid, ?::uuid, 2, 1, 1, pg_catalog.clock_timestamp())
                ON CONFLICT (account_id, actor_id) DO UPDATE SET
                    rev_epoch = access.acc_subject_epochs.rev_epoch + 1,
                    updated_at = pg_catalog.clock_timestamp()
                RETURNING rev_epoch AS epoch_val
                SQL,
            'role_epoch' => <<<'SQL'
                INSERT INTO access.acc_subject_epochs (account_id, actor_id, rev_epoch, role_epoch, app_seat_epoch, updated_at)
                VALUES (?::uuid, ?::uuid, 1, 2, 1, pg_catalog.clock_timestamp())
                ON CONFLICT (account_id, actor_id) DO UPDATE SET
                    role_epoch = access.acc_subject_epochs.role_epoch + 1,
                    updated_at = pg_catalog.clock_timestamp()
                RETURNING role_epoch AS epoch_val
                SQL,
            'app_seat_epoch' => <<<'SQL'
                INSERT INTO access.acc_subject_epochs (account_id, actor_id, rev_epoch, role_epoch, app_seat_epoch, updated_at)
                VALUES (?::uuid, ?::uuid, 1, 1, 2, pg_catalog.clock_timestamp())
                ON CONFLICT (account_id, actor_id) DO UPDATE SET
                    app_seat_epoch = access.acc_subject_epochs.app_seat_epoch + 1,
                    updated_at = pg_catalog.clock_timestamp()
                RETURNING app_seat_epoch AS epoch_val
                SQL,
        };

        $row = $this->connection()->selectOne($sql, [$accountId, $actorId], false);

        return $row === null ? 1 : (int) $row->epoch_val;
    }

    private function connection(): ConnectionInterface
    {
        return $this->database instanceof Closure ? ($this->database)() : $this->database;
    }
}
