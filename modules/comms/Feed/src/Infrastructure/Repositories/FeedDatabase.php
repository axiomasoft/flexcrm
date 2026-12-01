<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

final readonly class FeedDatabase implements FeedTransaction
{
    public function __construct(private DatabaseManager $database, private SafeTenantRuntime $runtime,
        private TenantSqlGuard $guard) {}

    public function run(ScopeContext $scope, Closure $work): mixed
    {
        $connection = $this->database->connection('pgsql');

        return $this->runtime->run($connection, $scope, $work);
    }

    public function connection(): Connection
    {
        $connection = $this->database->connection('pgsql');
        $this->guard->context($connection);

        return $connection;
    }
}
