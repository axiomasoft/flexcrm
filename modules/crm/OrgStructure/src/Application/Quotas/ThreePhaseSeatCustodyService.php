<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Quotas;

use Closure;
use FlexCrm\Modules\OrgStructure\Application\Actions\AcquireQuotaCustodyAction;

final readonly class ThreePhaseSeatCustodyService
{
    public function __construct(private AcquireQuotaCustodyAction $action) {}

    /**
     * @param  array<string, mixed>  $claims
     * @param  Closure(string): void  $stageLocal
     * @param  Closure(string, string): void  $finalizeLocal
     */
    public function acquire(
        array $claims,
        string $key,
        string $metric,
        ?string $holder,
        string $localInputDigest,
        Closure $stageLocal,
        Closure $finalizeLocal,
        ?Closure $remainingMs = null,
    ): bool {
        return $this->action->execute(
            $claims, $key, $metric, $holder, $localInputDigest, $stageLocal, $finalizeLocal, $remainingMs,
        );
    }
}
