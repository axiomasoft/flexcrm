<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Outbox\EntityLifecycleOutboxPublisher;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Operations\OperationContext;
use LogicException;

final readonly class TaskCreationEvents
{
    /** @param array<string, list<string>> $consumers */
    public function __construct(private ScopedDatabasePort $database, private array $consumers, private OutboxWriter $writer = new OutboxWriter(rejectFloats: true)) {}

    public function publish(string $event, string $taskId, array $payload, OperationContext $context): void
    {
        $db = $this->database->connection();
        $company = $context->activeCompanyId?->value ?? throw new LogicException('A task event requires its company.');
        $core = new EntityLifecycleOutboxPublisher($db, $this->writer);
        $created = $core->created(EntityRef::of('tasks.task', $taskId), [
            'account_id' => $context->accountId->value, 'company_id' => $company, 'actor_id' => $context->actorUserId->value,
            'active_role_id' => $context->activeRoleId?->value, 'traceparent' => $context->traceparent, 'operation_id' => $context->operationId->value,
        ], $this->consumers[EntityLifecycleOutboxPublisher::CREATED] ?? []);
        $envelope = $this->writer->buildEnvelope(
            eventId: UuidV7::generate(), eventType: $event, producerCell: 'crm', routingScope: 'intra_account',
            accountId: $context->accountId->value, scopeId: $company, originScopeType: 'company', originScopeId: $company,
            actorType: 'human', actorId: $context->actorUserId->value, activeRoleId: $context->activeRoleId?->value,
            orderingKey: 'tasks.task:'.$taskId, orderingSeq: 1, revision: 1, traceparent: $context->traceparent, payload: $payload,
            causationId: $context->operationId->value,
        );
        $receipt = $this->writer->write($db, $envelope, $this->consumers[$event] ?? []);
        if ($receipt->eventId !== $envelope->eventId || $created->eventId === $receipt->eventId) {
            throw new LogicException('Invalid task creation event receipts.');
        }
    }
}
