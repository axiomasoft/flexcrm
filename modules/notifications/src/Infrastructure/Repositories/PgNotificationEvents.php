<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexCrm\Modules\Notifications\Application\Ports\NotificationEventStore;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgNotificationEvents implements NotificationEventStore
{
    public function __construct(private DatabaseManager $database, private SafeTenantRuntime $runtime,
        private TariffGatePort $tariffs) {}

    public function clear(ScopeContext $scope, string $event, string $actor, ?string $company): void
    {
        $this->run($scope, static function (Connection $db) use ($scope, $event, $actor, $company): void {
            $db->affectingStatement(
                "INSERT INTO comms.msg_realtime_publish_intents
                    (account_id, company_id, source_event_id, recipient_id, disposition, event_name, expires_at)
                 VALUES (?, ?, ?, ?, 'clear', 'comms.session.revoked', 'infinity')
                 ON CONFLICT DO NOTHING",
                [$scope->accountId, $company, $event, $actor],
            );
        });
    }

    /** @param callable(list<string>, bool): void $stage */
    public function forTargets(ScopeContext $scope, string $company, string $post, string $event, ?string $after, callable $stage): ?string
    {
        $limit = min(50, (int) ($this->tariffs->limitFor($scope->accountId, 'soc.fanout_batch_size') ?? '50'));
        if ($limit < 1) {
            throw new LogicException('Feed fanout is disabled by the signed tariff.');
        }

        return $this->run($scope, static function (Connection $db) use ($scope, $company, $post, $event, $after, $stage, $limit): ?string {
            $rows = $after === null
                ? $db->select(
                    "SELECT user_id FROM social.feed_announcement_targets
                     WHERE company_id = ? AND post_id = ? AND status = 'pending' ORDER BY user_id LIMIT ?",
                    [$company, $post, $limit],
                    false,
                )
                : $db->select(
                    "SELECT user_id FROM social.feed_announcement_targets
                     WHERE company_id = ? AND post_id = ? AND status = 'pending' AND user_id > ? ORDER BY user_id LIMIT ?",
                    [$company, $post, $after, $limit],
                    false,
                );
            $users = array_map(static fn (object $row): string => (string) $row->user_id, $rows);
            if ($users === []) {
                return null;
            }
            $scopeBroadcast = $db->selectOne(
                "SELECT 1 FROM social.feed_post_meta
                 WHERE company_id = ? AND post_id = ? AND requires_ack = true AND surface_kind = 'company.feed' LIMIT 1",
                [$company, $post],
                false,
            ) !== null;
            $stage($users, !$scopeBroadcast);
            if ($scopeBroadcast) {
                $db->table('audit.ntf_realtime_delivery_intents')->insertOrIgnore([
                    'account_id' => $scope->accountId, 'company_id' => $company, 'source_event_id' => $event,
                    'recipient_id' => $company, 'delivery_mode' => 'channel_broadcast', 'event_name' => 'ntf.created',
                    'payload_json' => '{}', 'is_mandatory_immediate' => true,
                ]);
            }

            return count($users) === $limit ? end($users) : null;
        });
    }

    public function batch(ScopeContext $scope, callable $operation): void
    {
        $this->run($scope, $operation);
    }

    private function run(ScopeContext $scope, callable $work): mixed
    {
        $connection = $this->database->connection('pgsql');
        if ($connection->getConfig('username') !== 'comms_social_worker' || !$scope->scopeMode->isSystem()
            || !$scope->verifyBinding || $scope->binding === null || $scope->gucPrefix !== 'flexcrm' || $scope->scopeGucNoun !== 'company') {
            throw new LogicException('Notification event processing requires a bound Comms worker.');
        }

        return $this->runtime->run($connection, $scope, fn () => $work($connection));
    }
}
