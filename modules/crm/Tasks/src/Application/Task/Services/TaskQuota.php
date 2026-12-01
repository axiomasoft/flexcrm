<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Services;

use Brick\Math\BigInteger;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

final readonly class TaskQuota
{
    public function __construct(private TariffGatePort $tariffs) {}

    public function limit(PreparedAuthorization $grant, string $key): ?string
    {
        return $this->tariffs->limitFor($grant->accountId, $key, minimumEpoch: $grant->policyEpoch, localEntityCap: true);
    }

    public static function assertRoom(int $current, ?string $limit): void
    {
        if ($limit !== null && BigInteger::of($limit)->isLessThanOrEqualTo($current)) {
            throw TaskRuleViolation::quotaExceeded('The per-task quota would be exceeded.');
        }
    }
}
