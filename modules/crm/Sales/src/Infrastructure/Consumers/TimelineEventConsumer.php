<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Consumers;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\RelationsSweepPort;
use FlexCrm\Modules\Sales\Contracts\TimelineEntryDto;
use FlexCrm\Modules\Sales\Contracts\TimelineWriterPort;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use Illuminate\Database\Connection;
use UnexpectedValueException;

final readonly class TimelineEventConsumer implements ConsumerHandlerInterface
{
    public function __construct(
        private Connection $db,
        private ScopeContext $tenant,
        private TenantSqlGuard $guard,
        private TimelineWriterPort $writer,
        private RelationsSweepPort $entities,
    ) {}

    public function consumerName(): string
    {
        return 'crm-timeline';
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        $company = $event->scopeId;
        $prefix = explode('.', $event->eventType, 2)[0];
        $producer = match ($prefix) {
            'comms' => 'comms',
            'tsk', 'proc' => 'crm',
            'vaulter' => 'files',
            default => null,
        };
        if ($company === null || $event->accountId !== $this->tenant->accountId
            || $event->eventId !== $delivery->eventId || $this->tenant->binding?->recoveryGeneration === null
            || $producer === null || $event->producerCell !== $producer
            || $event->originScopeType !== 'company' || $event->originScopeId !== $company) {
            throw new UnexpectedValueException('Timeline delivery provenance is invalid.');
        }
        $payload = $event->payload['timeline'] ?? null;
        if (!is_array($payload) || !is_array($payload['targets'] ?? null) || !array_is_list($payload['targets'])
            || count($payload['targets']) < 1 || count($payload['targets']) > 50) {
            throw new UnexpectedValueException('Timeline delivery requires a typed target projection.');
        }
        $targets = [];
        foreach ($payload['targets'] as $ref) {
            if (!is_array($ref) || !is_string($ref['entity_type'] ?? null) || !is_string($ref['entity_id'] ?? null)
                || !is_bool($primary = $ref['is_primary'] ?? false)) {
                throw new UnexpectedValueException('Timeline delivery requires valid target entries.');
            }
            $targets[] = new TimelineTarget($ref['entity_type'], $ref['entity_id'], $primary);
        }
        $visibility = is_string($payload['visibility_scope'] ?? null)
            ? TimelineVisibility::tryFrom($payload['visibility_scope'])
            : null;
        if ($visibility === null) {
            throw new UnexpectedValueException('Timeline delivery visibility scope is invalid.');
        }
        $sourceRefId = $payload['source_ref_id'] ?? null;
        $title = $payload['title'] ?? null;
        $body = $payload['body'] ?? null;
        if (($sourceRefId !== null && !is_string($sourceRefId))
            || ($title !== null && !is_string($title))
            || ($body !== null && !is_string($body))) {
            throw new UnexpectedValueException('Timeline delivery metadata must be scalar strings.');
        }
        $scope = new ScopeContext(
            'flexcrm', $this->tenant->accountId, $this->tenant->incarnation, $company, ScopeMode::Scoped, [$company],
            $event->actorId, null, $this->tenant->searchPath, scopeGucNoun: 'company', binding: $this->tenant->binding,
        );
        TenantSqlTransaction::run($this->db, $scope, fn () => $this->guard->within($this->db, $scope, function () use (
            $company, $targets, $event, $visibility, $producer, $prefix, $sourceRefId, $title, $body,
        ): void {
            $refs = array_map(static fn (TimelineTarget $target): array => [
                'entity_type' => $target->type, 'entity_id' => $target->id,
            ], $targets);
            $found = $this->entities->existsBatch($this->db, $company, $refs);
            foreach ($targets as $target) {
                if (($found[$target->type.':'.$target->id] ?? false) !== true) {
                    throw new UnexpectedValueException('Timeline target is absent from the source company.');
                }
            }
            $this->writer->append($this->db, new TimelineEntryDto(
                $company, $event->occurredAt, $event->eventType, $visibility,
                $producer, $targets, $event->actorId, $event->eventId,
                sourceRefType: $prefix, sourceRefId: $sourceRefId,
                title: $title, body: $body,
            ));
        }));
    }
}
