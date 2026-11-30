<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

interface DeadlinePort
{
    public function statementTimeoutMs(): int;
}
