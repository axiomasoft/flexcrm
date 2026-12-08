<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Outbox;

use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Outbox\Consumer\ConsumeBatchResult;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Workflows\Application\Actions\DispatchAutomationEventAction;
use FlexCrm\Modules\Workflows\Application\Actions\DispatchAutomationEventInput;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\Connection;
use UnexpectedValueException;

/** Binds each delivered entity change to its verified physical tenant before invoking Workflows. */
final readonly class EntityUpdateConsumer implements ConsumerHandlerInterface
{
    public const string NAME = 'workflows.auto_core_updated';
    public const string EVENT = 'core.entity.updated.v1';

    /** @param Closure(Connection, Closure): DispatchAutomationEventAction $resolveHandler */
    public function __construct(
        private Connection $worker,
        private ScopeContext $tenant,
        private TenantSqlGuard $guard,
        private Closure $resolveHandler,
        private int $batchSize,
    ) {}

    public function consumerName(): string
    {
        return self::NAME;
    }

    #[\NoDiscard]
    public function consume(FencedConsumer $consumer, string $workerId): ConsumeBatchResult
    {
        return $consumer->consumeBatch($this->worker, $this, $workerId, $this->batchSize);
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        $company = $event->scopeId;
        $payload = $event->payload;
        if ($event->eventId !== $delivery->eventId || $event->eventType !== self::EVENT || $event->schemaVersion !== 1
            || $event->producerCell !== 'crm' || $event->routingScope !== 'intra_account' || $event->accountId !== $this->tenant->accountId
            || $this->tenant->binding?->recoveryGeneration === null || $event->originScopeType !== 'company'
            || $company === null || $event->originScopeId !== $company || ($payload['company_id'] ?? null) !== $company
            || !is_string($payload['entity_type'] ?? null) || !is_string($payload['entity_id'] ?? null) || !is_array($payload['changes'] ?? null)) {
            throw new UnexpectedValueException('Invalid CRM entity update delivery.');
        }
        $entity = EntityRef::of($payload['entity_type'], $payload['entity_id']);
        if (($payload['entity_urn'] ?? null) !== $entity->toUrn()) {
            throw new UnexpectedValueException('Entity update payload references different entities.');
        }

        $actor = $event->actorId ?? $this->tenant->actorId ?? throw new UnexpectedValueException('Missing automation actor.');
        $role = $event->actorId === null ? $this->tenant->activeRoleId : $event->activeRoleId;
        $scope = new ScopeContext(
            $this->tenant->gucPrefix, $this->tenant->accountId, $this->tenant->incarnation, $company, ScopeMode::Scoped,
            [$company], $actor, $role, $this->tenant->searchPath, extensionGucs: ['flexcrm.active_company_id' => $company],
            scopeGucNoun: 'company', binding: $this->tenant->binding,
        );
        $within = fn (Closure $work): mixed => TenantSqlTransaction::run(
            $this->worker, $scope, fn (): mixed => $this->guard->within($this->worker, $scope, $work),
        );
        $action = ($this->resolveHandler)($this->worker, $within);
        $ctx = new OperationContext(
            UuidV7::fromString($event->accountId), UuidV7::fromString($company), $scope->scopeMode->value, [$company],
            UuidV7::fromString($actor), $role === null ? null : UuidV7::fromString($role), null, [], 0,
            UuidV7::fromString($event->eventId), $event->eventId,
            $event->traceparent ?? '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00',
            hrtime(true) + FencedConsumer::DEFAULT_LEASE_TTL_SECONDS * 1_000_000_000, 'in_process',
        );
        $result = $action->execute(new DispatchAutomationEventInput(
            entityType: $entity->type->value, entityRef: $entity->type->value.':'.$entity->id->value,
            triggerEvent: 'field_changed', correlationId: $event->correlationId ?? $event->eventId,
            causationId: $event->eventId, changedFields: array_keys($payload['changes']), snapshot: $payload['changes'],
        ), $ctx);
        foreach ($result->outcomes as $outcome) {
            if ($outcome->reason === 'idempotency' && in_array($outcome->status, ['queued', 'running'], true)) {
                throw new UnexpectedValueException('An earlier automation delivery has an unsettled run.');
            }
        }
    }
}
