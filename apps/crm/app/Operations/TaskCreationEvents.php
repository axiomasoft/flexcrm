<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Outbox\EntityLifecycleOutboxPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStatusEvents;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Operations\OperationContext;
use LogicException;

final readonly class TaskCreationEvents implements TaskStatusEvents
{
    public function __construct(
        private ScopedDatabasePort $database,
        private EntityLifecycleOutboxPublisher $entities,
        private CrmEventSubscriptions $subscriptions,
        private OutboxWriter $writer = new OutboxWriter(rejectFloats: true),
    ) {}

    public function publish(string $event, string $taskId, array $payload, OperationContext $context): void
    {
        $metadata = $this->metadata($context);
        $created = $this->entities->created(EntityRef::of('tasks.task', $taskId), $metadata);
        if ($this->writeTaskEvent($event, $taskId, 1, $payload, $metadata) === $created->eventId) {
            throw new LogicException('Expected separate task and entity creation events.');
        }
    }

    public function statusChanged(TaskSnapshot $task, string $status, int $version, ?string $reason, OperationContext $context): void
    {
        $metadata = $this->metadata($context);
        $taskEvent = $this->writeTaskEvent('tasks.task.status_changed.v1', $task->id, $version, [
            'company_id' => $task->companyId, 'task_id' => $task->id, 'from_status' => $task->status,
            'to_status' => $status, 'version' => $version, 'reason' => $reason,
        ], $metadata);
        $updated = $this->entities->updated(EntityRef::of('tasks.task', $task->id), ['status' => $status], $metadata);
        if ($updated->eventId === $taskEvent) {
            throw new LogicException('Expected separate task and entity status events.');
        }
    }

    private function metadata(OperationContext $context): array
    {
        return [
            'account_id' => $context->accountId->value,
            'company_id' => $context->activeCompanyId?->value ?? throw new LogicException('A task event requires its company.'),
            'actor_id' => $context->actorUserId->value, 'active_role_id' => $context->activeRoleId?->value,
            'traceparent' => $context->traceparent, 'operation_id' => $context->operationId->value,
        ];
    }

    private function writeTaskEvent(string $event, string $taskId, int $version, array $payload, array $metadata): string
    {
        $envelope = $this->writer->buildEnvelope(
            eventId: UuidV7::generate(), eventType: $event, producerCell: 'crm', routingScope: 'intra_account',
            accountId: $metadata['account_id'], scopeId: $metadata['company_id'], originScopeType: 'company', originScopeId: $metadata['company_id'],
            actorType: 'human', actorId: $metadata['actor_id'], activeRoleId: $metadata['active_role_id'],
            orderingKey: 'tasks.task:'.$taskId, orderingSeq: $version, revision: $version, traceparent: $metadata['traceparent'], payload: $payload,
            causationId: $metadata['operation_id'],
        );
        if ($this->subscriptions->write($this->database->connection(), $envelope)->eventId !== $envelope->eventId) {
            throw new LogicException('Invalid task event receipt.');
        }
        return $envelope->eventId;
    }
}
