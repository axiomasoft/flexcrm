<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports;

use Illuminate\Database\ConnectionInterface;

interface VerticalBlueprintRepository
{
    public function register(ConnectionInterface $db, string $module, string $key, array $blueprint): void;

    public function get(ConnectionInterface $db, string $module, string $key): array;
}
