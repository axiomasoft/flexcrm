<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Application\Ports\FeedReadAdmission;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Illuminate\Database\DatabaseManager;

final readonly class FeedDatabase implements FeedTransaction
{
    public function __construct(private DatabaseManager $database, private SafeTenantRuntime $runtime,
        private TenantSqlGuard $guard, private ?Container $container = null) {}

    public function run(ScopeContext $scope, Closure $work): mixed
    {
        $connection = $this->database->connection('pgsql');

        if (!isset($scope->extensionGucs['feed.admission_permission'])) {
            return $this->runtime->run($connection, $scope, $work);
        }

        return $this->runtime->run($connection, $scope, function (Connection $db) use ($scope, $work): mixed {
            if (!$this->container?->bound(FeedReadAdmission::class)) {
                throw new AccessDeniedHttpException();
            }
            $this->container->make(FeedReadAdmission::class)->assertCurrent($db, $scope);

            return $work($db);
        });
    }

    public function connection(): Connection
    {
        $connection = $this->database->connection('pgsql');
        $this->guard->context($connection);

        return $connection;
    }
}
