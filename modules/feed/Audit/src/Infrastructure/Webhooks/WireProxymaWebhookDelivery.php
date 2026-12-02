<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Webhooks;

use FlexChassis\Wire\Client\{WireClient, WireDeadlineBudget};
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\Audit\Application\Webhooks\DeliveryResult;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\ProxymaWebhookDelivery;

final readonly class WireProxymaWebhookDelivery implements ProxymaWebhookDelivery
{
    public const string PATH = '/internal/v1/proxyma/deliver-webhook';
    public const string OPERATION = 'ai.proxyma.deliver_webhook';

    public function __construct(private WireClient $client, private WireContext $context) {}

    public function deliver(string $attemptId, string $subscriptionId, string $destination, string $rawBody,
        array $headers): DeliveryResult
    {
        $receipt = $this->client->call(new WireOperation(self::OPERATION, 'POST', self::PATH), $this->context,
            $attemptId, $attemptId, json_encode([
                'subscription_id' => $subscriptionId,
                'target_url' => $destination,
                'body_base64' => base64_encode($rawBody),
                'headers' => $headers,
            ], JSON_THROW_ON_ERROR), $headers['traceparent'], budget: WireDeadlineBudget::start(5000));
        $result = $receipt->result;
        if ($result->outcome === WireOutcome::Unknown) {
            return new DeliveryResult(null, 'proxyma_delivery_uncertain', uncertain: true);
        }
        if ($result->outcome === WireOutcome::NotApplied) {
            if ($result->status === 409) {
                return new DeliveryResult(null, 'proxyma_delivery_uncertain', uncertain: true);
            }
            $retryAfter = $result->problem->retry_after ?? null;
            return in_array($result->status, [403, 422], true)
                ? new DeliveryResult($result->status, 'proxyma_destination_forbidden')
                : new DeliveryResult($result->status, 'proxyma_delivery_rejected',
                    is_int($retryAfter) && $retryAfter >= 0 ? $retryAfter : null);
        }

        $status = $result->data->http_status ?? null;
        $retryAfter = $result->data->retry_after_seconds ?? null;
        if (!is_int($status) || $status < 100 || $status > 599
            || ($retryAfter !== null && (!is_int($retryAfter) || $retryAfter < 0))) {
            return new DeliveryResult(null, 'proxyma_invalid_receipt', uncertain: true);
        }

        return new DeliveryResult($status, null, $retryAfter);
    }
}
