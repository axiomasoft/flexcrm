<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Application;

use FlexCrm\Modules\ExternalEgress\Contracts\WebhookEgressPort;
use FlexCrm\Modules\ExternalEgress\Domain\WebhookDestinationPolicy;
use InvalidArgumentException;
use stdClass;

final readonly class DeliverWebhookHandler
{
    private const UUID_V7 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';
    private const HEADERS = [
        'X-FlexCrm-Delivery-Id', 'X-FlexCrm-Webhook-Timestamp', 'X-FlexCrm-Signature',
        'X-FlexCrm-Event-Type', 'X-FlexCrm-Event-Id', 'traceparent',
    ];

    public function __construct(private WebhookDestinationPolicy $policy, private WebhookEgressPort $egress) {}

    /** @return array<string, mixed> */
    public function execute(stdClass $p, string $traceparent): array
    {
        if (!is_string($p->subscription_id ?? null) || !preg_match(self::UUID_V7, $p->subscription_id)
            || !is_string($p->target_url ?? null) || !is_string($p->body_base64 ?? null)
            || !(($p->headers ?? null) instanceof stdClass)) {
            throw new InvalidArgumentException('Invalid webhook request.');
        }
        $bytes = base64_decode($p->body_base64, true);
        $headers = get_object_vars($p->headers);
        if ($bytes === false || $bytes === '' || strlen($bytes) > 262_144
            || count($headers) !== count(self::HEADERS)) {
            throw new InvalidArgumentException('Invalid webhook body or header set.');
        }
        foreach (self::HEADERS as $name) {
            if (!is_string($headers[$name] ?? null) || !preg_match('/\A[\x21-\x7e]{1,256}\z/', $headers[$name])) {
                throw new InvalidArgumentException('Invalid webhook header.');
            }
        }
        $timestamp = $headers['X-FlexCrm-Webhook-Timestamp'];
        if (!preg_match(self::UUID_V7, $headers['X-FlexCrm-Delivery-Id'])
            || !preg_match(self::UUID_V7, $headers['X-FlexCrm-Event-Id'])
            || !preg_match('/\A[0-9]{1,10}\z/', $timestamp)
            || !preg_match('/\At='.preg_quote($timestamp, '/').'(?:,v1=[a-f0-9]{64}){1,2}\z/', $headers['X-FlexCrm-Signature'])
            || $headers['traceparent'] !== $traceparent) {
            throw new InvalidArgumentException('Webhook signed headers failed validation.');
        }
        $this->policy->host($p->target_url);

        $headers['Content-Type'] = 'application/json';
        return $this->egress->deliver($p->subscription_id, $p->target_url, $bytes, $headers);
    }
}
