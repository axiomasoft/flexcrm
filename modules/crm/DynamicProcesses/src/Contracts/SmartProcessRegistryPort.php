<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Contracts;

interface SmartProcessRegistryPort
{
    public function create(array $input): array;

    public function get(string $slug): array;

    public function list(?string $after = null): array;

    public function update(string $slug, array $input): array;

    public function archive(string $slug): void;
}
