<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Persistence;

use Closure;
use FlexChassis\Runtime\TenantSqlGuard;
use Illuminate\Database\Connection;

final readonly class PgConnectionResolver
{
    /** @var Closure(): Connection */
    private Closure $resolver;

    /** @param (callable(): Connection)|Connection $source */
    public function __construct(callable|Connection $source, private ?TenantSqlGuard $guard = null)
    {
        $this->resolver = $source instanceof Connection ? static fn (): Connection => $source : Closure::fromCallable($source);
    }

    public function tenantConnection(): Connection
    {
        return ($this->resolver)();
    }

    public function connection(): Connection
    {
        $connection = $this->tenantConnection();
        $this->guard?->context($connection);

        return $connection;
    }
}
