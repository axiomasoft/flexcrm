<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgMessengerTransaction implements MessengerTransaction
{
    public function __construct(private DatabaseManager $database, private SafeTenantRuntime $runtime) {}

    public function run(ScopeContext $scope, Closure $work): mixed
    {
        $connection = $this->database->connection('pgsql');
        if ($scope->binding === null || !$scope->verifyBinding || $scope->gucPrefix !== 'flexcrm' || $scope->scopeGucNoun !== 'company'
            || !in_array($connection->getConfig('username'), ['comms_social_runtime', 'comms_social_worker'], true)
            || ($scope->scopeMode->isSystem() && $connection->getConfig('username') !== 'comms_social_worker')) {
            throw new LogicException('Messenger requires a verified Comms runtime transaction.');
        }

        return $this->runtime->run($connection, $scope, $work);
    }
}
