<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Webhooks;

use Closure;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Contracts\{ConsumedDelivery, ConsumerHandlerInterface};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\Audit\Application\Webhooks\Actions\DeliverOutboundWebhookJob;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookFanoutStore;
use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl;

final readonly class OutboundWebhookOutboxConsumer implements ConsumerHandlerInterface
{
    public const string CONSUMER = 'comms.webhook_outbound';
    public const string JOB = 'comms.webhook.deliver';

    /** @param Closure(EventEnvelope): ScopeContext $scopeFor */
    public function __construct(
        private WebhookFanoutStore $store,
        private QueueRegistry $queue,
        private ConnectionHygiene $hygiene,
        private Closure $scopeFor,
    ) {}

    public function consumerName(): string
    {
        return self::CONSUMER;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        if ($event->producerCell !== 'comms' || $event->routingScope !== 'intra_account' || $event->actorType === 'ai_agent' || $event->scopeId === null
            || !in_array($event->eventType, WebhookControl::EVENT_TYPES, true) || self::containsWhisper($event->payload)) {
            return;
        }

        $this->hygiene->assertIdle();
        $scope = ($this->scopeFor)($event);
        foreach ($this->store->stage($scope, $event) as $id) {
            $this->hygiene->assertIdle();
            $receipt = $this->queue->dispatch(self::JOB,
                ['account_id' => $scope->accountId, 'company_id' => $scope->scopeId, 'delivery_id' => $id],
                DeliverOutboundWebhookJob::QUEUE);
            if (!is_int($receipt) && !is_string($receipt)) {
                throw new \RuntimeException('Webhook delivery was not queued.');
            }
        }
    }

    private static function containsWhisper(array $payload): bool
    {
        foreach ($payload as $key => $value) {
            if (($key === 'message_kind' && $value === 'internal_whisper') || (is_array($value) && self::containsWhisper($value))) {
                return true;
            }
        }

        return false;
    }
}
