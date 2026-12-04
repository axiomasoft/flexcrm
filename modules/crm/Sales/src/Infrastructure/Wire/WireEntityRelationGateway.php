<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Wire;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireDeadlineClass;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexCrm\Modules\Sales\Domain\Contracts\EntityRelationGateway;
use FlexCrm\Modules\Sales\Infrastructure\Outbox\SalesOutboxPublisher;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Links entities in `entities.entity_relations` exclusively via Wire `entities.relations.link`
 * outside DB transactions (S04, `WireDeadlineBudget >= 201ms`), or persists a transactional outbox intent
 * when invoked inside an open `Tx1` transaction (zero direct SQL into `entities.*`).
 */
final readonly class WireEntityRelationGateway implements EntityRelationGateway
{
    public const string WIRE_PATH = '/internal/v1/entities/relations/link';

    public const string OUTBOX_INTENT_EVENT = 'sales.entity_relation_intent.v1';

    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /** @var (Closure(OperationContext): WireContext)|null */
    private ?Closure $wireContextFactory;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     * @param (Closure(OperationContext): WireContext)|null $wireContextFactory
     */
    public function __construct(
        ConnectionInterface|Closure $connection,
        private ?WireClient $wireClient = null,
        ?Closure $wireContextFactory = null,
        private ?SalesOutboxPublisher $outboxPublisher = null,
    ) {
        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
        $this->wireContextFactory = $wireContextFactory;
    }

    public function linkRelation(
        string $companyId,
        string $sourceType,
        string $sourceId,
        string $targetType,
        string $targetId,
        string $relationKind,
        array $metadata,
        OperationContext $ctx,
    ): array {
        $db = ($this->connection)();

        if (TransactionState::isOpen($db)) {
            $this->persistOutboxIntent($companyId, $sourceType, $sourceId, $targetType, $targetId, $relationKind, $metadata, $ctx);

            return [
                'dispatched_via' => 'outbox_intent',
                'relation_kind' => $relationKind,
                'changed' => true,
            ];
        }

        if ($this->wireClient === null || $this->wireContextFactory === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'sales.entity_relation_gateway_unavailable',
                detail: 'WireEntityRelationGateway requires WireClient when invoked outside a transaction.',
            );
        }

        $remainingMs = intdiv($ctx->deadlineMonotonicNs - hrtime(true), 1_000_000);
        if ($remainingMs < WireDeadlineBudget::CALLER_MIN_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: 'Caller monotonic deadline budget is below 201ms minimum threshold for Wire entities.relations.link.',
                context: ['remaining_ms' => $remainingMs],
                httpStatusOverride: 408,
            );
        }
        $budget = WireDeadlineBudget::start(min($remainingMs, WireDeadlineBudget::MAX_MS));
        $operation = new WireOperation(
            name: 'entities.relations.link',
            method: 'POST',
            path: self::WIRE_PATH,
            callers: ['crm', 'ai'],
            mutation: true,
        );

        $wireCtx = ($this->wireContextFactory)($ctx);
        $json = json_encode([
            'sourceType' => $sourceType,
            'sourceId' => $sourceId,
            'targetType' => $targetType,
            'targetId' => $targetId,
            'relationKind' => $relationKind,
            'metadataJson' => $metadata === [] ? '{}' : json_encode($metadata, JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR);

        $receipt = $this->wireClient->call(
            operation: $operation,
            context: $wireCtx,
            operationId: $ctx->operationId->value,
            idempotencyKey: $ctx->idempotencyKey ?? $ctx->operationId->value,
            json: $json,
            traceparent: $ctx->traceparent,
            class: WireDeadlineClass::Standard,
            budget: $budget,
        );

        return [
            'dispatched_via' => 'wire',
            'relation_kind' => $relationKind,
            'changed' => $receipt->outcome->isSuccess(),
        ];
    }

    /**
     * @param array<string, string|int|bool|null> $metadata
     */
    private function persistOutboxIntent(
        string $companyId,
        string $sourceType,
        string $sourceId,
        string $targetType,
        string $targetId,
        string $relationKind,
        array $metadata,
        OperationContext $ctx,
    ): void {
        if ($this->outboxPublisher === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'sales.outbox_publisher_unavailable',
                detail: 'In-transaction relation linking requires SalesOutboxPublisher.',
            );
        }

        $eventId = UuidV7::generate();
        $occurredAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $payload = [
            'company_id' => $companyId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'relation_kind' => $relationKind,
            'metadata' => $metadata,
        ];

        $event = new class($eventId, $occurredAt, $sourceId, $payload) implements DomainEvent {
            /**
             * @param array<string, mixed> $payload
             */
            public function __construct(
                private readonly string $eventId,
                private readonly DateTimeImmutable $occurredAt,
                private readonly string $sourceId,
                private readonly array $payload,
            ) {}

            public function eventId(): string
            {
                return $this->eventId;
            }

            public function eventType(): string
            {
                return WireEntityRelationGateway::OUTBOX_INTENT_EVENT;
            }

            public function schemaVersion(): int
            {
                return 1;
            }

            public function occurredAt(): DateTimeImmutable
            {
                return $this->occurredAt;
            }

            public function orderingKey(): string
            {
                return 'sales:relation:'.$this->sourceId;
            }

            public function payload(): array
            {
                return $this->payload;
            }
        };

        $_receipt = $this->outboxPublisher->publishDomainEvent($event, $ctx);
    }
}
