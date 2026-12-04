<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Outbox;

use Closure;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Outbox\Contracts\OutboxPublishReceipt;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Sdk\Operations\OperationContext;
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
        $companyId = $ctx->activeCompanyId?->value;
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
}
