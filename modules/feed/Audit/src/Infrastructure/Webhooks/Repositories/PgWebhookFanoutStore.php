<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\{WebhookEventProjection, WebhookFanoutStore};
use Illuminate\Database\ConnectionInterface;

final readonly class PgWebhookFanoutStore implements WebhookFanoutStore
{
    public function __construct(private ConnectionInterface $db, private WebhookEventProjection $projection,
        private TariffGatePort $tariffs) {}

    public function stage(ScopeContext $scope, EventEnvelope $event): array
    {
        if ($scope->accountId !== $event->accountId || $scope->scopeId === null || $scope->scopeId !== $event->scopeId) {
            throw new \InvalidArgumentException('Outbox event is outside the verified company scope.');
        }
        if (!$this->tariffs->hasFeature($scope->accountId, 'audit.webhooks.enabled')) {
            return [];
        }

        $subscriptions = TenantSqlTransaction::readOnly($this->db, $scope, fn () => $this->db
            ->table('audit.webhook_subscriptions')->where('is_active', true)->whereNull('deleted_at')
            ->whereRaw('? = ANY(event_types)', [$event->eventType])->get(['id', 'target_url', 'active_role_id', 'revision']));
        $ids = [];
        foreach ($subscriptions as $subscription) {
            $data = $this->projection->project($scope, $event, $subscription->active_role_id);
            if ($data === null) {
                continue;
            }
            $body = (new JcsCanonicalizer())->canonicalize(json_encode((object) $data, JSON_THROW_ON_ERROR), zeroFloat: true);
            $trace = $event->traceparent ?? '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00';
            $id = $this->stageOne($scope, $event, $subscription, $body, $trace);
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function stageOne(ScopeContext $scope, EventEnvelope $event, object $subscription, string $body, string $trace): ?string
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($event, $subscription, $body, $trace): ?string {
            $this->db->insert(<<<'SQL'
                INSERT INTO audit.webhook_deliveries (account_id, company_id, subscription_id, outbox_event_id,
                    event_type, traceparent, raw_body, payload_jcs_sha256, destination_url, projection_role_id)
                SELECT account_id, company_id, id, ?, ?, ?, ?, ?, target_url, active_role_id
                  FROM audit.webhook_subscriptions WHERE id = ? AND revision = ? AND is_active AND deleted_at IS NULL
                ON CONFLICT (subscription_id, outbox_event_id) DO NOTHING
                SQL, [$event->eventId, $event->eventType, $trace, $body, hash('sha256', $body),
                    $subscription->id, $subscription->revision]);

            return $this->db->table('audit.webhook_deliveries')->where('subscription_id', $subscription->id)
                ->where('outbox_event_id', $event->eventId)->whereIn('status', ['pending', 'retrying'])->value('id');
        });
    }
}
