<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexCrm\Modules\Notifications\Application\Ports\NotificationEventStore;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgNotificationEvents implements NotificationEventStore
{
    public function __construct(
        private DatabaseManager $database,
        private SafeTenantRuntime $runtime,
        private ?TariffGatePort $tariffs = null,
    ) {}

    public function clear(ScopeContext $scope, string $event, string $actor, ?string $company): void
    {
        $this->run($scope, static function (Connection $db) use ($scope, $event, $actor, $company): void {
            $db->affectingStatement(
                "INSERT INTO messenger.msg_realtime_publish_intents
                    (account_id, company_id, source_event_id, recipient_id, disposition, event_name, expires_at)
                 VALUES (?, ?, ?, ?, 'clear', 'comms.session.revoked', 'infinity')
                 ON CONFLICT DO NOTHING",
                [$scope->accountId, $company, $event, $actor],
            );
        });
    }

    public function batch(ScopeContext $scope, callable $operation): void
    {
        $this->run($scope, $operation);
    }

    private function run(ScopeContext $scope, callable $work): mixed
    {
        $connection = $this->database->connection('pgsql');
        if (!in_array($connection->getConfig('username'), ['messenger_worker', 'messenger_worker'], true)
            || !$scope->scopeMode->isSystem()
            || !$scope->verifyBinding
            || $scope->binding === null
            || $scope->gucPrefix !== 'flexcrm'
            || $scope->scopeGucNoun !== 'company') {
            throw new LogicException('Notification event processing requires a bound Messenger worker.');
        }

        return $this->runtime->run($connection, $scope, fn () => $work($connection));
    }
}
