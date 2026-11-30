<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Repositories;

use FlexCrm\Modules\OrgStructure\Application\Ports\OrgCachePort;
use Illuminate\Contracts\Cache\Factory;
use Throwable;

final readonly class TenantCacheRepository implements OrgCachePort
{
    public function __construct(private Factory $caches) {}

    public function get(string $key): mixed
    {
        return $this->caches->store('tenant')->get($key);
    }

    public function put(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->caches->store('tenant')->put($key, $value, $ttlSeconds);
    }

    public function forget(string $key): void
    {
        $this->caches->store('tenant')->forget($key);
    }

    public function forgetSafely(string $key): void
    {
        try {
            $this->forget($key);
        } catch (Throwable $error) {
            report($error);
        }
    }
}
