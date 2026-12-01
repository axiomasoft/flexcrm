<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\Audit\Application\Actions\AppendAuditRecordAction;
use RuntimeException;

final readonly class AuditIngestor implements ConsumerHandlerInterface
{
    public const string CONSUMER = 'events_audit';

    /** @param \Closure(?string): ScopeContext $scopeForCompany */
    public function __construct(private AppendAuditRecordAction $append, private \Closure $scopeForCompany) {}

    public function consumerName(): string
    {
        return self::CONSUMER;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        $scope = ($this->scopeForCompany)($event->scopeId);
        if ($scope->accountId !== $event->accountId || $scope->scopeId !== $event->scopeId
            || !$scope->scopeMode->isSystem() || $delivery->eventId !== $event->eventId) {
            throw new RuntimeException('Outbox delivery does not match the audit worker tenant.');
        }

        $this->append->handle($scope, [
            'action' => $event->eventType,
            'entity_type' => $event->originScopeType,
            'entity_id' => $event->originScopeId,
            'before_diff' => $event->payload['before_diff'] ?? null,
            'after_diff' => $event->payload['after_diff'] ?? null,
        ], $event->eventId, [
            'type' => $event->actorType, 'id' => $event->actorId, 'active_role_id' => $event->activeRoleId,
        ], $event->traceparent);
    }
}
