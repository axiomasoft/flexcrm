<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Quotas;

use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Meters\SeatOccupancy;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class TarifflerSeatOccupancyHandler
{
    public const string METRIC = QuotaMetrics::SEAT_METRIC;

    public function __construct(
        private AuthorityVerifier $verifier,
        private UsageStore $usage,
        private QuotaStore $quotas,
    ) {}

    public static function holderQuery(AccessQuery $accountQuery, string $holder): AccessQuery
    {
        return new AccessQuery(
            $accountQuery->space,
            $accountQuery->actor,
            new Ref('flexcrm', 'identity', UsageStore::uuid($holder)),
            self::METRIC,
            $accountQuery->serviceContext,
        );
    }

    public function change(
        PostgresConnection $db,
        CommandIdentity $identity,
        AccessQuery $accountQuery,
        AccessQuery $holderQuery,
        string $pool,
        ?string $allocation,
    ): CommandReceipt {
        if (CentralConnection::database() !== $db || $db->transactionLevel() !== 0) {
            throw new WireError('control_plane_unavailable', 503, 'Seat changes require the verified control connection in Tx0.', true);
        }

        $pool = UsageStore::uuid($pool);
        $seat = $allocation === null ? null : UsageStore::uuid($allocation);

        if (!self::poolMatches($db, $identity->space->externalId, $accountQuery->beneficiary, self::METRIC, $pool, PoolMode::Seats)) {
            throw new WireError('control_plane_unavailable', 503, 'The account seat pool is unavailable.', true);
        }

        // SeatOccupancy uses the beneficiary as the holder. The signed authority is
        // account-scoped and was prepared for this exact holder, pool and operation.
        $adapter = new class ($this->verifier, $accountQuery, $holderQuery) implements AuthorityVerifier {
            public function __construct(
                private readonly AuthorityVerifier $delegate,
                private readonly AccessQuery $account,
                private readonly AccessQuery $holder,
            ) {}

            public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
            {
                $evidence = $query === $this->holder
                    ? $this->delegate->verify($this->account, $action, $operationKey)->evidences : [];

                return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, $evidence);
            }
        };

        $action = $seat === null ? SeatOccupancy::ACQUIRE : SeatOccupancy::RELEASE;
        $proof = $this->usage->authorizeRevision($adapter, $identity, $holderQuery, $action, SeatOccupancy::input($holderQuery, $pool, $seat));
        if ($proof instanceof CommandReceipt) {
            return $proof;
        }

        return $this->usage->runRevision(
            $identity,
            $holderQuery,
            $proof,
            static function (): void {},
            fn (PostgresConnection $tx): CommandEffect => $this->changeLocked($tx, $identity, $accountQuery, $holderQuery, $pool, $seat),
        );
    }

    /**
     * Read-only occupancy snapshot for reconciliation and read paths (F1).
     * Never creates allocations, leases, or movements.
     *
     * @return array{
     *     pool_id: string,
     *     owner_matches: bool,
     *     granted: ?string,
     *     used: ?string,
     *     held: ?string,
     *     active_count: int,
     *     available: ?string,
     *     consistent: bool,
     *     active_allocation_ids: list<string>
     * }
     */
    public function inspectOccupancy(
        PostgresConnection $db,
        string $space,
        Ref $account,
        string $pool,
    ): array {
        $space = UsageStore::uuid($space);
        $pool = UsageStore::uuid($pool);

        if ($db->transactionLevel() > 0) {
            return $this->inspectOccupancyInTransaction($db, $space, $account, $pool);
        }

        /** @var array{
         *     pool_id: string,
         *     owner_matches: bool,
         *     granted: ?string,
         *     used: ?string,
         *     held: ?string,
         *     active_count: int,
         *     available: ?string,
         *     consistent: bool,
         *     active_allocation_ids: list<string>
         * } $snapshot
         */
        $snapshot = $db->transaction(function () use ($db, $space, $account, $pool): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->inspectOccupancyInTransaction($db, $space, $account, $pool);
        });

        return $snapshot;
    }

    /**
     * @return array{
     *     pool_id: string,
     *     owner_matches: bool,
     *     granted: ?string,
     *     used: ?string,
     *     held: ?string,
     *     active_count: int,
     *     available: ?string,
     *     consistent: bool,
     *     active_allocation_ids: list<string>
     * }
     */
    private function inspectOccupancyInTransaction(
        PostgresConnection $db,
        string $space,
        Ref $account,
        string $pool,
    ): array {
        $ownerMatches = self::poolMatches($db, $space, $account, self::METRIC, $pool, PoolMode::Seats);
        if (!$ownerMatches) {
            return [
                'pool_id' => $pool,
                'owner_matches' => false,
                'granted' => null,
                'used' => null,
                'held' => null,
                'active_count' => 0,
                'available' => null,
                'consistent' => false,
                'active_allocation_ids' => [],
            ];
        }

        $balance = $this->quotas->balance($db, $space, $pool);
        $activeIds = array_values(array_map(
            static fn (mixed $id): string => (string) $id,
            $this->usage->table($db, 'entitlements.trf_seat_allocations', $space)
                ->where('pool_id', $pool)
                ->whereNull('released_at')
                ->orderBy('acquired_at')
                ->orderBy('id')
                ->pluck('id')
                ->all(),
        ));
        $activeCount = count($activeIds);
        $granted = ($balance !== null && $balance->mode === PoolMode::Seats->value) ? $balance->granted : null;
        $used = ($balance !== null && $balance->mode === PoolMode::Seats->value) ? $balance->used : null;
        $held = ($balance !== null && $balance->mode === PoolMode::Seats->value) ? $balance->held : null;
        $available = null;
        if ($granted !== null && $used !== null && $held !== null) {
            $remaining = bcsub($granted, bcadd($used, $held, 0), 0);
            $available = bccomp($remaining, '0', 0) < 0 ? '0' : $remaining;
        }

        return [
            'pool_id' => $pool,
            'owner_matches' => true,
            'granted' => $granted,
            'used' => $used,
            'held' => $held,
            'active_count' => $activeCount,
            'available' => $available,
            'consistent' => $granted !== null
                && $used !== null
                && $held !== null
                && bccomp($used, (string) $activeCount, 0) === 0,
            'active_allocation_ids' => $activeIds,
        ];
    }

    private function changeLocked(
        PostgresConnection $db,
        CommandIdentity $identity,
        AccessQuery $accountQuery,
        AccessQuery $holderQuery,
        string $pool,
        ?string $seat,
    ): CommandEffect {
        $space = $identity->space->externalId;
        $balance = $this->quotas->lockPools($db, $space, [$pool])[$pool] ?? null;
        if (
            $balance === null
            || $balance->mode !== PoolMode::Seats->value
            || $balance->granted === null
            || !self::poolMatches($db, $space, $accountQuery->beneficiary, self::METRIC, $pool, PoolMode::Seats)
        ) {
            return UsageStore::reject('seat_pool_unavailable');
        }

        $allocations = $this->usage->table($db, 'entitlements.trf_seat_allocations', $space)->where('pool_id', $pool);
        $member = $holderQuery->beneficiary->key();
        $at = CatalogStore::timestamp(CommandJournal::now($db));

        if ($seat === null) {
            $activeCount = (string) (clone $allocations)->whereNull('released_at')->count();
            if (bccomp($balance->used, $activeCount, 0) !== 0) {
                throw new WireError(
                    'seat_pool_inconsistent',
                    503,
                    'The seat pool counter does not match active allocations; reconcile before new assignments.',
                    true,
                );
            }

            /** @var (stdClass&object{id: string, acquired_at: string, acquire_key: string})|null $active */
            $active = (clone $allocations)
                ->where('member_ref', $member)
                ->whereNull('released_at')
                ->first(['id', 'acquired_at', 'acquire_key']);
            if ($active !== null) {
                if ($active->acquire_key === $identity->operationKey) {
                    return new CommandEffect(
                        ref: $active->id,
                        body: ['acquired_at' => CatalogStore::timestamp(new DateTimeImmutable($active->acquired_at))],
                    );
                }

                throw new WireError('seat_already_allocated', 409, 'The seat belongs to a different acquisition command.');
            }

            if (bccomp(bcadd($balance->used, $balance->held, 0), $balance->granted, 0) >= 0) {
                return UsageStore::reject('seat_capacity_exhausted');
            }

            $newSeat = (string) Str::uuid();
            $db->table('entitlements.trf_seat_allocations')->insert([
                'space_id' => $space,
                'id' => $newSeat,
                'pool_id' => $pool,
                'member_ref' => $member,
                'acquired_at' => $at,
                'acquire_key' => $identity->operationKey,
            ]);
            $this->movement($db, $identity, $pool, $newSeat, $at, 1);

            return new CommandEffect(ref: $newSeat, body: ['acquired_at' => $at]);
        }

        /** @var (stdClass&object{released_at: ?string})|null $existing */
        $existing = (clone $allocations)
            ->where('id', $seat)
            ->where('member_ref', $member)
            ->first(['released_at']);
        if ($existing === null) {
            return UsageStore::reject('seat_unavailable');
        }
        if ($existing->released_at !== null) {
            return new CommandEffect(
                ref: $seat,
                body: ['released_at' => CatalogStore::timestamp(new DateTimeImmutable($existing->released_at))],
            );
        }

        $updated = (clone $allocations)
            ->where('id', $seat)
            ->where('member_ref', $member)
            ->whereNull('released_at')
            ->update(['released_at' => $at, 'release_key' => $identity->operationKey]);
        if ($updated !== 1) {
            throw new WireError('command_in_progress', 409, 'The seat allocation changed before release.', true, 1);
        }

        $this->movement($db, $identity, $pool, $seat, $at, -1);

        return new CommandEffect(ref: $seat, body: ['released_at' => $at]);
    }

    private function movement(
        PostgresConnection $db,
        CommandIdentity $identity,
        string $pool,
        string $seat,
        string $at,
        int $delta,
    ): void {
        $space = $identity->space->externalId;
        $db->table('entitlements.trf_movements')->insert([
            'space_id' => $space,
            'effect_key' => CanonicalJson::commandDigest([$identity->kind, $seat]),
            'kind' => $identity->kind,
            'source_ref' => $identity->source->key(),
            'pool_id' => $pool,
            'seat_id' => $seat,
            'delta_used' => $delta,
            'effective_at' => $at,
        ]);
        $this->quotas->query($db, 'trf_pool_balances', $space)
            ->where('pool_id', $pool)
            ->increment('used', $delta);
    }

    /** Older removal intents identify a holder and predate a specific allocation reference. */
    public function legacyReleaseRef(
        PostgresConnection $db,
        AccessQuery $holder,
        string $pool,
        string $key,
        string $operation,
    ): string {
        $rows = $db->table('entitlements.trf_seat_allocations')->useWritePdo()->where([
            'space_id' => $holder->space->externalId, 'pool_id' => $pool, 'member_ref' => $holder->beneficiary->key(),
        ]);
        $ref = (clone $rows)->where('release_key', $key)->value('id');
        $ref ??= $rows->whereNull('released_at')
            ->whereRaw("acquired_at < pg_catalog.uuid_extract_timestamp(?::uuid) + interval '1 millisecond'", [$operation])
            ->orderByDesc('acquired_at')->orderByDesc('id')->value('id');

        return $ref ?? throw new WireError('allocation_not_found', 404, 'The allocation is unavailable.');
    }

    public static function poolMatches(
        PostgresConnection $db,
        string $space,
        Ref $account,
        string $metric,
        string $pool,
        PoolMode $mode,
    ): bool {
        return self::pools($db, $space, $account, $metric, $mode)->where('p.id', $pool)->exists();
    }

    public static function pool(
        PostgresConnection $db,
        string $space,
        Ref $account,
        string $metric,
        PoolMode $mode,
    ): string {
        $pools = self::pools($db, $space, $account, $metric, $mode)->limit(2)->pluck('p.id');
        if ($pools->count() !== 1) {
            throw new WireError('control_plane_unavailable', 503, 'The account occupancy pool is unavailable.', true);
        }

        return $pools->first();
    }

    private static function pools(
        PostgresConnection $db,
        string $space,
        Ref $account,
        string $metric,
        PoolMode $mode,
    ): Builder {
        return $db->table('entitlements.trf_pools as p')->useWritePdo()
            ->join('entitlements.trf_meters as m', static function ($join): void {
                $join->on('m.space_id', '=', 'p.space_id')->on('m.id', '=', 'p.meter_id');
            })
            ->where('p.space_id', $space)->whereRaw('p.owner_ref = ?::jsonb', [$account->key()])
            ->where('m.meter_key', $metric)->where('p.mode', $mode->value);
    }
}
