<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;

final readonly class WireDeadlineAdapter implements DeadlineClock
{
    public function __construct(private WireDeadlineBudget $budget) {}

    public function statementTimeoutMs(): int
    {
        return $this->budget->statementTimeoutMs();
    }
}
