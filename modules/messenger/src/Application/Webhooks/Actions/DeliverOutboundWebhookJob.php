<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Actions;

use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Webhooks\DeliveryResult;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\{ProxymaWebhookDelivery, WebhookDeliveryStore, WebhookSecretCipher};
use FlexCrm\Modules\Audit\Application\Webhooks\Services\{WebhookRetryPolicy, WebhookSignature};
use Ramsey\Uuid\Uuid;

final readonly class DeliverOutboundWebhookJob
{
    public const string QUEUE = 'comms:comms-webhooks-outbound';

    public function __construct(
        private WebhookDeliveryStore $store,
        private ProxymaWebhookDelivery $proxyma,
        private WebhookSecretCipher $cipher,
        private TariffGatePort $tariffs,
    ) {}

    public function handle(ScopeContext $scope, string $id): void
    {
        $enabled = $this->tariffs->hasFeature($scope->accountId, 'comms.webhooks.enabled');
        $token = Uuid::uuid7()->toString();
        $delivery = $this->store->claim($scope, $id, $token);
        if ($delivery === null) {
            return;
        }

        $now = time();
        $operation = $delivery['operation_id'];
        $headers = $delivery['attempt_headers'] === null ? null
            : json_decode($delivery['attempt_headers'], true, flags: JSON_THROW_ON_ERROR);
        $uncertain = $delivery['recovering'] && ($headers !== null || $operation === null);
        if (!$enabled || $operation === null || ($headers !== null && $now - (int) $headers['X-FlexCrm-Webhook-Timestamp'] >= 300)) {
            $error = $uncertain ? 'proxyma_delivery_unresolved' : 'webhook_tariff_disabled';
            $this->record($scope, $delivery, $token, new DeliveryResult(410, $error));

            return;
        }
        if ($now >= $delivery['started'] + 86400) {
            $error = $uncertain ? 'proxyma_delivery_unresolved' : 'webhook_delivery_expired';
            $this->record($scope, $delivery, $token, new DeliveryResult(410, $error));

            return;
        }
        if ($headers === null) {
            try {
                $headers = $this->headers($scope, $delivery, $now);
            } catch (\InvalidArgumentException | \RuntimeException) {
                $this->record($scope, $delivery, $token, new DeliveryResult(503, 'webhook_signing_unavailable'));

                return;
            }
            if (!$this->store->prepare($scope, $id, $token, $headers)) {
                return;
            }
        }

        try {
            // Recover an expired lease by replaying the exact Wire operation and committed request body.
            $result = $this->proxyma->deliver($operation, $delivery['subscription_id'], $delivery['destination_url'],
                $delivery['raw_body'], $headers);
        } catch (\Throwable) {
            $result = new DeliveryResult(null, 'proxyma_delivery_uncertain', uncertain: true);
        }
        $this->record($scope, $delivery, $token, $result);
    }

    private function record(ScopeContext $scope, array $delivery, string $token, DeliveryResult $result): void
    {
        [$status, $delay] = WebhookRetryPolicy::decide($result, $delivery['attempt_count'], $delivery['started'], time());
        $this->store->settle($scope, $delivery['id'], $token, $result, $status, $delay);
    }

    private function headers(ScopeContext $scope, array $row, int $now): array
    {
        if (!hash_equals($row['payload_jcs_sha256'], hash('sha256', $row['raw_body']))) {
            throw new \RuntimeException('Stored webhook body does not match the recorded digest.');
        }

        $decrypt = fn (string $hex): string => $this->cipher->decrypt(hex2bin($hex), $scope->accountId,
            (string) $scope->scopeId, $row['subscription_id']);
        $secrets = [$decrypt($row['active_secret'])];
        if ($row['previous_secret'] !== null && $row['previous_expires'] > $now) {
            $secrets[] = $decrypt($row['previous_secret']);
        }

        return [
            'X-FlexCrm-Delivery-Id' => $row['id'],
            'X-FlexCrm-Webhook-Timestamp' => (string) $now,
            'X-FlexCrm-Event-Type' => $row['event_type'],
            'X-FlexCrm-Event-Id' => $row['outbox_event_id'],
            'X-FlexCrm-Signature' => WebhookSignature::sign($now, $row['id'], $row['raw_body'], ...$secrets),
            'traceparent' => $row['traceparent'],
        ];
    }
}
