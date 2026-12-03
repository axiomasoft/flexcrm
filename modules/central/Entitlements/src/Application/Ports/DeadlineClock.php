<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

interface DeadlineClock
{
    public function statementTimeoutMs(): int;
}
