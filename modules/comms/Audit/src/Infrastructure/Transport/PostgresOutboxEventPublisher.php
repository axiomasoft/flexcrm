<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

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

        return $this->carrier->enqueue($scope, $event, [...$consumers, AuditIngestor::CONSUMER]);
    }
}
