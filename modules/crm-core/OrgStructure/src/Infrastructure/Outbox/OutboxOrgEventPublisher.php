<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Outbox;

use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;

final readonly class OutboxOrgEventPublisher implements OrgOutboxPort
{
    public function __construct(
        private PgConnectionResolver $connections,
        private OutboxWriter $writer = new OutboxWriter('integration', rejectFloats: true),
    ) {}

    /**
     * @param  list<string>  $consumers
     */
    public function publish(
        OrgActorContext $context,
        DomainEvent $event,
        int $orderingSeq,
        int $revision,
        ?string $scopeId = null,
        array $consumers = [],
    ): void {
        $isSystem = $context->actorType === 'system';
        if (!$isSystem && (!in_array($context->actorType, ['human', 'ai_agent'], true)
            || $context->actorId === '' || $context->activeRoleId === null || $context->activeRoleId === '')) {
            throw new OrgValidationException('Org outbox events need a human or AI actor with an active role, or an explicit system actor.');
        }
        $actorId = $isSystem ? null : OrgIdentifier::assertUuid($context->actorId, 'actor_id');
        $activeRoleId = $isSystem ? null : OrgIdentifier::assertUuid((string) $context->activeRoleId, 'active_role_id');
        $traceparent = $context->traceparent ?? ('00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');

        $originScopeId = $scopeId ?? $context->accountId;

        $envelope = $this->writer->buildEnvelope(
            eventId: $event->eventId(),
            eventType: $event->eventType(),
            producerCell: 'crm-core',
            routingScope: 'intra_account',
            accountId: $context->accountId,
            scopeId: $scopeId,
            originScopeType: $scopeId !== null ? 'company' : 'account',
            originScopeId: $originScopeId,
            actorType: $context->actorType,
            actorId: $actorId,
            activeRoleId: $activeRoleId,
            orderingKey: $event->orderingKey(),
            orderingSeq: max(1, $orderingSeq),
            revision: max(0, $revision),
            traceparent: $traceparent,
            payload: $event->payload(),
            schemaVersion: $event->schemaVersion(),
            occurredAt: $event->occurredAt(),
        );

        $this->writer->write($this->connections->connection(), $envelope, $consumers);
    }
}
