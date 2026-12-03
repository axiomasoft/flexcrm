<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface OrgCache
{
    public function get(string $key): mixed;

    public function put(string $key, mixed $value, int $ttlSeconds): void;

    public function forget(string $key): void;

    public function forgetSafely(string $key): void;
}
