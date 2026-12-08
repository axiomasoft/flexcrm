<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use App\Tenancy\OrgScopeFacility;
use FlexChassis\Runtime\Tenancy\ActiveScopeFrame;
use AzGuard\Storage\Contracts\ConnectionResolverInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Laravel\Internal\Database\GuardedConnection;

final readonly class TenantDynamicConnectionResolver implements ConnectionResolverInterface
{
    public function __construct(private Container $app, private DatabaseManager $database) {}

    public function connectionName(): string
    {
        $frame = $this->app->bound(OrgScopeFacility::ACTIVE) ? $this->app->make(OrgScopeFacility::ACTIVE) : null;
        if (!$frame instanceof ActiveScopeFrame || $this->app->make(TenantRuntime::class)->current()->context != $frame->isolation
            || !str_starts_with($frame->resource->route['database'] ?? '', 'acc_')) {
            throw new ContextDenied();
        }

        // The Tenant facility binds this alias to the verified acc_<hex> route for the current frame.
        return 'tenant';
    }

    public function connection(): Connection
    {
        $db = $this->database->connection($this->connectionName());
        if (!$db instanceof GuardedConnection || $db->getConfig('read') !== null) {
            throw new ContextDenied();
        }

        return $db;
    }
}
