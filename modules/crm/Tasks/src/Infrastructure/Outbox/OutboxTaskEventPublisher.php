<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Outbox;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class OutboxTaskEventPublisher implements TaskEventPublisher
{
    public const string DUE_REMINDER = 'tsk.task.due_reminder';

    public function __construct(
        private ScopedDatabasePort $db,
        private TaskRepository $tasks,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
    ) {}

    public function publish(string $event, string $taskId, int $version, array $payload): void
    {
        $this->write($this->db->connection(), $this->db->scope(), $event, $taskId, $version, $payload);
    }

    /** @param array<string, mixed> $payload */
    public function write(ConnectionInterface $db, ScopeContext $scope, string $event, string $taskId, int $version, array $payload): void
    {
        $company = $scope->scopeId ?? throw new LogicException('Task events require an active company.');
        $actor = $scope->actorId;
        $sequence = $this->tasks->nextEventSequence($db, $company, $taskId);
        $envelope = $this->outbox->buildEnvelope(
            eventId: UuidV7::generate(),
            eventType: $event,
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $scope->accountId,
            scopeId: $company,
            originScopeType: 'company',
            originScopeId: $company,
            actorType: $actor === null ? 'system' : 'human',
            actorId: $actor,
            activeRoleId: $scope->activeRoleId,
            orderingKey: 'tsk:task:'.$taskId,
            orderingSeq: $sequence,
            revision: $version,
            traceparent: $actor === null ? null : '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00',
            payload: ['company_id' => $company, 'task_id' => $taskId] + $payload,
        );
        $consumers = match ($event) {
            'tsk.timelog.added', 'task.result.submitted', 'task.result.accepted', 'task.result.returned', 'task.result.cancelled' => ['crm', 'comms'],
            self::DUE_REMINDER => ['comms'],
            default => ['comms', 'ai'],
        };
        if ($this->outbox->write($db, $envelope, $consumers)->eventId !== $envelope->eventId) {
            throw new LogicException('The outbox receipt does not match the task event.');
        }
    }
}
