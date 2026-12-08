<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Sales\Contracts\MergeEventPublisher;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use LogicException;

final readonly class OutboxMergeEventPublisher implements MergeEventPublisher
{
    public function __construct(
        private ScopedDatabasePort $database,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
    ) {}

    public function publish(RecordType $type, string $survivor, string $victim, int $version, string $traceparent): void
    {
        $scope = $this->database->scope();
        $company = $scope->scopeId ?? throw new LogicException('A merge must have an active company.');
        $event = $this->outbox->buildEnvelope(
            eventId: UuidV7::generate(),
            eventType: 'crm.'.$type->value.'.merged',
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $scope->accountId,
            scopeId: $company,
            originScopeType: 'company',
            originScopeId: $company,
            actorType: 'human',
            actorId: $scope->actorId,
            activeRoleId: $scope->activeRoleId,
            orderingKey: 'crm:'.$type->value.':'.$survivor,
            orderingSeq: $version,
            revision: $version,
            traceparent: $traceparent,
            payload: ['entity_type' => $type->value, 'survivor_id' => $survivor, 'victim_id' => $victim],
        );
        $receipt = $this->outbox->write($this->database->connection(), $event);
        if ($receipt->eventId !== $event->eventId) {
            throw new LogicException('The outbox receipt does not match the merge event.');
        }
    }
}
