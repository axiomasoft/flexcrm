<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Contracts;

interface VerticalSmartProcessRegistryPort
{
    /** Register a blueprint under a licensed account's module registry. */
    public function register(string $module, string $key, array $blueprint): void;

    public function install(string $module, string $key): array;
}
