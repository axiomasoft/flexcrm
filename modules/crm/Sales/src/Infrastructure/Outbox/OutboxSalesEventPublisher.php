<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Outbox;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use LogicException;

final readonly class OutboxSalesEventPublisher implements SalesEventPublisher
{
    public function __construct(
        private ScopedDatabasePort $database,
        private OutboxWriter $writer = new OutboxWriter(rejectFloats: true),
    ) {}

    public function publish(string $event, string $entity, string $id, int $version, array $payload): void
    {
        $scope = $this->database->scope();
        $company = $scope->scopeId ?? throw new LogicException('CRM events require a company scope.');
        $envelope = $this->writer->buildEnvelope(
            eventId: UuidV7::generate(),
            eventType: $event,
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $scope->accountId,
            scopeId: $company,
            originScopeType: 'company',
            originScopeId: $company,
            actorType: 'human',
            actorId: $scope->actorId,
            activeRoleId: $scope->activeRoleId,
            orderingKey: 'crm:'.$entity.':'.$id,
            orderingSeq: $version,
            revision: $version,
            traceparent: '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
            payload: ['entity_type' => $entity, 'entity_id' => $id, 'company_id' => $company] + $payload,
        );
        if ($this->writer->write($this->database->connection(), $envelope)->eventId !== $envelope->eventId) {
            throw new LogicException('The outbox receipt does not match the CRM event.');
        }
    }
}
