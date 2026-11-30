<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Quotas;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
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
        $occupancy = new SeatOccupancy($this->usage, $this->quotas, $adapter);
        $result = $allocation === null
            ? $occupancy->acquireSeat($identity, $holderQuery, $pool)
            : $occupancy->releaseSeat($identity, $holderQuery, $pool, $allocation);

        if ($allocation === null && $result->resultCode === CommandResultCode::Succeeded
            && !$db->table('entitlements.trf_seat_allocations')->useWritePdo()->where([
                'space_id' => $identity->space->externalId, 'pool_id' => $pool,
                'id' => $result->resultRef, 'acquire_key' => $identity->operationKey,
            ])->whereNull('released_at')->exists()) {
            throw new WireError('seat_already_allocated', 409, 'The seat belongs to a different acquisition command.');
        }

        return $result;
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
