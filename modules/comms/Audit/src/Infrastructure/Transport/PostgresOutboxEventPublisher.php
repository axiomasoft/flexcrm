<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookOutboxConsumer;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditOutboxCarrier;
use FlexCrm\Modules\Audit\Contracts\EventPublisherPort;
use FlexCrm\Modules\Audit\Contracts\PublishedEventReceipt;
use InvalidArgumentException;

final readonly class PostgresOutboxEventPublisher implements EventPublisherPort
{
    public function __construct(private AuditOutboxCarrier $carrier) {}

    public function publish(object $scope, object $event, array $consumers = []): PublishedEventReceipt
    {
        if (!$scope instanceof ScopeContext || !$event instanceof EventEnvelope) {
            throw new InvalidArgumentException('Audit event publishing requires ScopeContext and EventEnvelope.');
        }
        NatsJetStreamEventPublisher::requireScope($scope, $event);

        if ($event->producerCell === 'comms' && $event->scopeId !== null && in_array($event->eventType, WebhookControl::EVENT_TYPES, true)) {
            $consumers[] = OutboundWebhookOutboxConsumer::CONSUMER;
        }

        return $this->carrier->enqueue($scope, $event, [...$consumers, AuditIngestor::CONSUMER]);
    }
}
