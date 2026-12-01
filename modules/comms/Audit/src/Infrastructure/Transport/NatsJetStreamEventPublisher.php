<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookOutboxConsumer;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Transport\Nats64ShardSubjectRouter;
use FlexChassis\Outbox\Transport\NatsJetStreamTriggerSeam;
use FlexCrm\Modules\Audit\Application\Ports\AuditTransportState;
use FlexCrm\Modules\Audit\Contracts\EventPublisherPort;
use FlexCrm\Modules\Audit\Contracts\PublishedEventReceipt;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Throwable;

final readonly class NatsJetStreamEventPublisher implements EventPublisherPort
{
    public function __construct(
        private ConnectionInterface $db,
        private PostgresOutboxEventPublisher $primary,
        private AuditTransportState $state,
        private NatsJetStreamTriggerSeam $seam,
    ) {}

    public function publish(object $scope, object $event, array $consumers = []): PublishedEventReceipt
    {
        if (!$scope instanceof ScopeContext || !$event instanceof EventEnvelope) {
            throw new InvalidArgumentException('Audit event publishing requires ScopeContext and EventEnvelope.');
        }
        self::requireScope($scope, $event);
        if ($event->producerCell === 'comms' && $event->scopeId !== null && in_array($event->eventType, WebhookControl::EVENT_TYPES, true)) {
            $consumers[] = OutboundWebhookOutboxConsumer::CONSUMER;
        }

        if (!$this->state->active($scope)) {
            return $this->primary->publish($scope, $event, $consumers);
        }

        $this->seam->activateForAccount($event->accountId);
        try {
            try {
                $receipt = TenantSqlTransaction::run($this->db, $scope,
                    fn () => $this->seam->publish($this->db, $event, [...$consumers, AuditIngestor::CONSUMER]));
            } catch (Throwable $error) {
                $this->seam->discardDeferredMessages($this->db);
                throw $error;
            }
            if (!TransactionState::isOpen($this->db)) {
                $this->seam->flushDeferredMessages($this->db);
            }
        } finally {
            $this->seam->deactivateForAccount($event->accountId);
        }

        return new PublishedEventReceipt(
            $receipt->eventId,
            $receipt->createdAtRaw,
            $receipt->occurredAtMs,
            $receipt->signaled,
            $receipt->consumers,
        );
    }

    public static function router(): Nats64ShardSubjectRouter
    {
        return new Nats64ShardSubjectRouter('FLEXCRM_EVT', 'flexcrm.evt.v1', 'fnv1a32');
    }

    /** @return list<array{name: string, storage: string, num_replicas: int, subjects: list<string>}> */
    public static function streams(): array
    {
        $router = self::router();
        $streams = [];
        for ($i = 0; $i < Nats64ShardSubjectRouter::SHARD_COUNT; $i++) {
            $streams[] = ['name' => $router->streamName($i), 'storage' => 'file', 'num_replicas' => 3,
                'subjects' => $router->consumerFilterSubjects([$i])];
        }

        return $streams;
    }

    public static function requireScope(ScopeContext $scope, EventEnvelope $event): void
    {
        AuditScope::requireBound($scope);
        if ($event->accountId !== $scope->accountId || $event->scopeId !== $scope->scopeId
            || (!$scope->scopeMode->isSystem() && ($event->actorId !== $scope->actorId || $event->activeRoleId !== $scope->activeRoleId))) {
            throw new InvalidArgumentException('Outbox event does not match the admitted audit scope.');
        }
    }
}
