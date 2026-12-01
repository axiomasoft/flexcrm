<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports;

use Illuminate\Database\ConnectionInterface;

interface SmartProcessQuota
{
    public function change(ConnectionInterface $db, int $delta, ?string $limit): void;
}
