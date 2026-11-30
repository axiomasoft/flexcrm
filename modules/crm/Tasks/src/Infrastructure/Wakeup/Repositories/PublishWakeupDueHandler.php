<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories;

use DateTimeZone;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PublishWakeupDueHandler implements WakeupHandlerInterface
{
    public const string EVENT = 'tasks.wakeup.due';

    public function __construct(private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true)) {}

    public function type(): WakeupTypeRegistry
    {
        return WakeupTypeRegistry::AckReminder;
    }

    public function handle(ConnectionInterface $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome
    {
        $wakeup = $lease->wakeup;
        $event = $this->outbox->buildEnvelope(
            eventId: $lease->id,
            eventType: self::EVENT,
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $scope->accountId,
            scopeId: $lease->companyId,
            originScopeType: 'company',
            originScopeId: $lease->companyId,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'tasks.wakeup:'.$lease->id,
            orderingSeq: 1,
            revision: 1,
            traceparent: null,
            payload: [
                'wakeup_id' => $lease->id,
                'wakeup_type' => $wakeup->type->value,
                'dedupe_key' => $wakeup->dedupeKey,
                'entity_type' => $wakeup->entityType,
                'entity_id' => $wakeup->entityId,
                'due_at' => $wakeup->dueAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                'payload_json' => $wakeup->payload,
            ],
        );
        $receipt = $this->outbox->write($db, $event, ['comms']);
        if ($receipt->eventId !== $lease->id) {
            throw new RuntimeException('Wakeup outbox receipt did not match the lease.');
        }

        return WakeupOutcome::Done;
    }
}
