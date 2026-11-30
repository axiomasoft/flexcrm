<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Quotas;

use DateTimeImmutable;
use FlexCrm\Modules\OrgStructure\Application\Actions\ApplyOverQuotaFreezeAction;

final readonly class OverQuotaFreezeApplicator
{
    public function __construct(private ApplyOverQuotaFreezeAction $action) {}

    /**
     * @param  list<string>  $administratorIds
     * @param  list<string>  $disabledModules
     * @return array{companies: int, seats: int, modules: int}
     */
    public function apply(
        string $account,
        int $policyEpoch,
        DateTimeImmutable $graceUntil,
        DateTimeImmutable $now,
        ?string $companyLimit,
        ?string $seatLimit,
        array $administratorIds,
        array $disabledModules,
    ): array {
        return $this->action->execute(
            $account, $policyEpoch, $graceUntil, $now, $companyLimit, $seatLimit, $administratorIds, $disabledModules,
        );
    }
}
