<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Entitlements\Application\Services\ControlPlaneSeatAllocator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Scheduled lease sweeper (every 30s/minute on `central-scheduler`) reclaiming expired
 * `reserved_lease` allocations (`release_reason = 'lease_expired'`, `assigned_seats - 1`, `pool_epoch++`)
 * when Tenant Plane failed before confirming `Tx1` (`S04`, `S05`, `ADR-N21`, `ADR-N39`).
 */
final class SweepExpiredSeatLeasesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly int $batchLimit = 200,
        public readonly ?string $asOfIso8601 = null,
    ) {}

    /**
     * @return array{
     *     swept_count: int,
     *     swept_allocation_ids: list<string>,
     *     updated_pools: array<string, array<string, mixed>>
     * }
     */
    public function handle(ControlPlaneSeatAllocator $allocator): array
    {
        $now = $this->asOfIso8601 !== null
            ? new DateTimeImmutable($this->asOfIso8601)
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $allocator->sweepExpiredLeases($now, $this->batchLimit);
    }
}
