<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Entitlements\Application\Services\OverQuotaGraceTransitionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Scheduled job (every 15 minutes on `central-scheduler` with `Schedule::alwaysOnOneServer()`)
 * enforcing Day 14 `grace_over_quota` -> `over_quota_enforced` transitions (`ADR-N23`, `ADR-N39`).
 *
 * Marks ONLY the excess `(assigned - purchased)` assignments as `read_only_excess`
 * ordered by `is_pinned DESC, seat_ordinal ASC, id ASC`, keeping paid seats `active`
 * and deleting strictly 0 bytes of customer data.
 */
final class EnforceOverQuotaGraceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly int $batchLimit = 100,
        public readonly ?string $asOfIso8601 = null,
    ) {}

    /**
     * @return array{
     *     processed_count: int,
     *     transitioned_pools: list<array<string, mixed>>,
     *     read_only_excess_count: int
     * }
     */
    public function handle(OverQuotaGraceTransitionService $transitionService): array
    {
        $now = $this->asOfIso8601 !== null
            ? new DateTimeImmutable($this->asOfIso8601)
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $transitionService->enforceAllDuePools($now, $this->batchLimit);
    }
}
