<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Outbox;

use Closure;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Contracts\OutboxPublishReceipt;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Transactional Outbox publisher for Sales domain events (`integration.events` via `OutboxWriter`).
 */
final readonly class SalesOutboxPublisher implements SalesEventPublisher
{
    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     */
    public function __construct(
        ConnectionInterface|Closure $connection,
        private OutboxWriter $outbox = new OutboxWriter('integration'),
    ) {
        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    /**
     * @param list<string> $consumers
     */
    #[\NoDiscard]
    public function publishDomainEvent(
        DomainEvent $event,
        OperationContext $ctx,
        ?string $eventTypeOverride = null,
        array $consumers = [],
        int $revision = 1,
    ): OutboxPublishReceipt {
        $db = ($this->connection)();
        $companyId = $ctx->activeCompanyId?->value;
        $eventId = $eventTypeOverride !== null ? UuidV7::generate() : $event->eventId();
        $envelope = $this->outbox->buildEnvelope(
            eventId: $eventId,
            eventType: $eventTypeOverride ?? $event->eventType(),
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $ctx->accountId->value,
            scopeId: $companyId,
            originScopeType: $companyId !== null ? 'company' : 'account',
            originScopeId: $companyId ?? $ctx->accountId->value,
            actorType: 'human',
            actorId: $ctx->actorUserId->value,
            activeRoleId: $ctx->activeRoleId?->value,
            orderingKey: $event->orderingKey(),
            orderingSeq: max(1, $revision),
            revision: max(1, $revision),
            traceparent: $ctx->traceparent,
            payload: $event->payload(),
            schemaVersion: $event->schemaVersion(),
            occurredAt: $event->occurredAt(),
            causationId: $ctx->operationId->value,
            correlationId: $ctx->operationId->value,
        );

        return $this->outbox->write($db, $envelope, $consumers);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function publish(string $event, string $entity, string $id, int $version, array $payload): void
    {
        $db = ($this->connection)();
        $accountId = (string) ($payload['account_id'] ?? $id);
        $companyId = isset($payload['company_id']) && is_string($payload['company_id']) ? $payload['company_id'] : null;
        $actorId = isset($payload['actor_id']) && is_string($payload['actor_id']) ? $payload['actor_id'] : null;

        $envelope = $this->outbox->buildEnvelope(
            eventId: UuidV7::generate(),
            eventType: $event,
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $accountId,
            scopeId: $companyId,
            originScopeType: $companyId !== null ? 'company' : 'account',
            originScopeId: $companyId ?? $accountId,
            actorType: $actorId !== null ? 'human' : 'system',
            actorId: $actorId,
            activeRoleId: null,
            orderingKey: 'sales:'.$entity.':'.$id,
            orderingSeq: max(1, $version),
            revision: max(1, $version),
            traceparent: null,
            payload: $payload,
        );

        $this->outbox->write($db, $envelope);
    }
}
