<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgMessengerTransaction implements MessengerTransaction
{
    public function __construct(
        private DatabaseManager $database,
        private SafeTenantRuntime $runtime,
        private ?Closure $assertAdmission = null,
    ) {}

    public function run(ScopeContext $scope, Closure $work): mixed
    {
        $connection = $this->database->connection('pgsql');
        if ($scope->binding === null || !$scope->verifyBinding || $scope->gucPrefix !== 'flexcrm' || $scope->scopeGucNoun !== 'company'
            || !in_array($connection->getConfig('username'), ['messenger_runtime', 'messenger_worker'], true)
            || ($scope->scopeMode->isSystem() && $connection->getConfig('username') !== 'messenger_worker')) {
            throw new LogicException('Messenger requires a verified Comms runtime transaction.');
        }

        return $this->runtime->run($connection, $scope, function (Connection $db) use ($scope, $work): mixed {
            if ($this->assertAdmission !== null) {
                ($this->assertAdmission)($db, $scope);
            } elseif (isset($scope->extensionGucs['messenger.incarnation'])) {
                throw new LogicException('Messenger session verification is unavailable.');
            }

            return $work($db);
        });
    }
}
