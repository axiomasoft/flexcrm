<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Outbox;

use Closure;
use Flex\Kernel\Events\DomainEvent;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use Flex\Outbox\Contracts\OutboxPublishReceipt;
use Flex\Outbox\Writer\OutboxWriter;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Transactional Outbox publisher for Commerce domain and integration events (`S02`, `S05`).
 */
final readonly class CommerceOutboxPublisher
{
    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /**
     * @param  ConnectionInterface|(Closure(): ConnectionInterface)  $connection
     */
    public function __construct(
        ConnectionInterface|Closure $connection,
        private OutboxWriter $outbox = new OutboxWriter('integration', rejectFloats: true),
    ) {
        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    /**
     * @param  list<string>  $consumers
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
        $companyId = $ctx->activeScopeId?->value;
        if ($companyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'commerce.active_company_required',
                detail: 'Publishing a Commerce domain event requires an active company scope.',
            );
        }

        $eventId = $eventTypeOverride !== null ? UuidV7::generate() : $event->eventId();
        $envelope = $this->outbox->buildEnvelope(
            eventId: $eventId,
            eventType: $eventTypeOverride ?? $event->eventType(),
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $ctx->accountId->value,
            scopeId: $companyId,
            originScopeType: 'company',
            originScopeId: $companyId,
            actorType: 'human',
            actorId: $ctx->actorId->value,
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
}
