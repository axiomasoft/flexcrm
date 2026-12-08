<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Infrastructure\Outbox;

use Closure;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Identifiers\UuidV7 as UuidV7Generator;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Outbox\Contracts\OutboxPublishReceipt;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Sdk\Entity\EntityRef;
use Illuminate\Database\ConnectionInterface;

/**
 * Publishes the 7 canonical entity lifecycle events (S01 §3) into `integration.events` through the chassis
 * OutboxWriter (`integration.publish_event_v1`, JCS digest, inside the caller's tenant transaction):
 *
 * 1. `core.entity.created.v1`
 * 2. `core.entity.updated.v1`
 * 3. `core.entity.acl_changed.v1` (monotonic `acl_version`)
 * 4. `core.entity.company_transferred.v1` (`old_company_id`, `new_company_id`, `acl_version`)
 * 5. `core.entity.merged.v1` (`merged_into`: source discussions become `read_only_merged`)
 * 6. `core.entity.archived.v1` / `core.entity.deleted.v1`
 * 7. `core.entity.erasure_requested.v1` (152-FZ pipeline with 402-FZ LegalHold check)
 */
final readonly class EntityLifecycleOutboxPublisher
{
    public const string CREATED = 'core.entity.created.v1';

    public const string UPDATED = 'core.entity.updated.v1';

    public const string ACL_CHANGED = 'core.entity.acl_changed.v1';

    public const string COMPANY_TRANSFERRED = 'core.entity.company_transferred.v1';

    public const string MERGED = 'core.entity.merged.v1';

    public const string ARCHIVED = 'core.entity.archived.v1';

    public const string DELETED = 'core.entity.deleted.v1';

    public const string ERASURE_REQUESTED = 'core.entity.erasure_requested.v1';

    /** @var list<string> */
    public const array CANONICAL_EVENT_TYPES = [
        self::CREATED,
        self::UPDATED,
        self::ACL_CHANGED,
        self::COMPANY_TRANSFERRED,
        self::MERGED,
        self::ARCHIVED,
        self::DELETED,
        self::ERASURE_REQUESTED,
    ];

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     * @param (Closure(ConnectionInterface, EventEnvelope): OutboxPublishReceipt)|null $publishToSubscribers
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
        private OutboxWriter $writer = new OutboxWriter('integration', rejectFloats: true),
        private ?Closure $publishToSubscribers = null,
    ) {}

    /**
     * @param array{account_id: string, company_id: string, actor_id: ?string, active_role_id: ?string, traceparent: ?string, operation_id?: string} $context
     */
    public function created(EntityRef $ref, array $context): OutboxPublishReceipt
    {
        return $this->publish(self::CREATED, $ref, [], $context);
    }

    /**
     * @param array<string, scalar|null|array<array-key, mixed>> $changes
     * @param array{account_id: string, company_id: string, actor_id: ?string, active_role_id: ?string, traceparent: ?string, operation_id?: string} $context
     */
    public function updated(EntityRef $ref, array $changes, array $context): OutboxPublishReceipt
    {
        return $this->publish(self::UPDATED, $ref, ['changes' => $changes], $context);
    }

    /**
     * @param array{account_id: string, company_id: string, actor_id: ?string, active_role_id: ?string, traceparent: ?string, operation_id?: string} $context
     * @param list<array{user_id: string, change: string}> $principals
     */
    public function aclChanged(EntityRef $ref, int $aclVersion, array $principals, array $context): OutboxPublishReceipt
    {
        return $this->publish(self::ACL_CHANGED, $ref, ['acl_version' => $aclVersion, 'principals' => $principals], $context);
    }

    /**
     * @param array{account_id: string, company_id: string, actor_id: ?string, active_role_id: ?string, traceparent: ?string, operation_id?: string} $context
     */
    public function companyTransferred(EntityRef $ref, string $oldCompanyId, string $newCompanyId, int $aclVersion, array $context): OutboxPublishReceipt
    {
        return $this->publish(self::COMPANY_TRANSFERRED, $ref, [
            'old_company_id' => $oldCompanyId,
            'new_company_id' => $newCompanyId,
            'acl_version' => $aclVersion,
        ], $context);
    }

    /**
     * @param array{account_id: string, company_id: string, actor_id: ?string, active_role_id: ?string, traceparent: ?string, operation_id?: string} $context
     */
    public function merged(EntityRef $source, EntityRef $mergedInto, array $context): OutboxPublishReceipt
    {
        return $this->publish(self::MERGED, $source, [
            'merged_into' => ['type' => $mergedInto->type->value, 'id' => $mergedInto->id->value],
        ], $context);
    }

    /**
     * @param array{account_id: string, company_id: string, actor_id: ?string, active_role_id: ?string, traceparent: ?string, operation_id?: string} $context
     */
    public function archived(EntityRef $ref, array $context): OutboxPublishReceipt
    {
        return $this->publish(self::ARCHIVED, $ref, [], $context);
    }

    /**
     * @param array{account_id: string, company_id: string, actor_id: ?string, active_role_id: ?string, traceparent: ?string, operation_id?: string} $context
     */
    public function deleted(EntityRef $ref, array $context): OutboxPublishReceipt
    {
        return $this->publish(self::DELETED, $ref, [], $context);
    }

    /**
     * @param array{account_id: string, company_id: string, actor_id: ?string, active_role_id: ?string, traceparent: ?string, operation_id?: string} $context
     */
    public function erasureRequested(EntityRef $ref, string $legalBasis, array $context): OutboxPublishReceipt
    {
        return $this->publish(self::ERASURE_REQUESTED, $ref, ['legal_basis' => $legalBasis], $context);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array{account_id: string, company_id: string, actor_id: ?string, active_role_id: ?string, traceparent: ?string, operation_id?: string} $context
     */
    public function publish(string $eventType, EntityRef $ref, array $payload, array $context): OutboxPublishReceipt
    {
        if (! in_array($eventType, self::CANONICAL_EVENT_TYPES, true)) {
            throw self::invalid(sprintf('"%s" is not a canonical core.entity.*.v1 event.', $eventType));
        }
        self::assertPayload($eventType, $payload);
        foreach (['account_id', 'company_id'] as $field) {
            if (preg_match(self::UUID_PATTERN, $context[$field]) !== 1) {
                throw self::invalid(sprintf('Event context %s must be a UUID.', $field));
            }
        }

        $isSystem = $context['actor_id'] === null;
        $eventId = UuidV7Generator::generate();
        $envelope = $this->writer->buildEnvelope(
            eventId: $eventId,
            eventType: $eventType,
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $context['account_id'],
            scopeId: $context['company_id'],
            originScopeType: 'company',
            originScopeId: $context['company_id'],
            actorType: $isSystem ? 'system' : 'human',
            actorId: $isSystem ? null : $context['actor_id'],
            activeRoleId: $isSystem ? null : $context['active_role_id'],
            orderingKey: 'entity:'.$ref->toUrn(),
            orderingSeq: self::orderingSeqOf($eventId),
            revision: is_int($payload['acl_version'] ?? null) ? $payload['acl_version'] : 0,
            traceparent: $isSystem ? null : $context['traceparent'],
            payload: [
                'entity_type' => $ref->type->value,
                'entity_id' => $ref->id->value,
                'entity_urn' => $ref->toUrn(),
                'company_id' => $context['company_id'],
            ] + $payload,
            schemaVersion: 1,
            causationId: $context['operation_id'] ?? null,
        );

        return $this->publishToSubscribers === null
            ? $this->writer->write($this->connection(), $envelope)
            : ($this->publishToSubscribers)($this->connection(), $envelope);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function assertPayload(string $eventType, array $payload): void
    {
        $required = match ($eventType) {
            self::ACL_CHANGED => ['acl_version'],
            self::COMPANY_TRANSFERRED => ['old_company_id', 'new_company_id', 'acl_version'],
            self::MERGED => ['merged_into'],
            self::ERASURE_REQUESTED => ['legal_basis'],
            default => [],
        };
        foreach ($required as $field) {
            if (! array_key_exists($field, $payload)) {
                throw self::invalid(sprintf('%s requires payload field "%s".', $eventType, $field));
            }
        }
        if (array_key_exists('acl_version', $payload) && (! is_int($payload['acl_version']) || $payload['acl_version'] < 0)) {
            throw self::invalid('acl_version must be a non-negative monotonic integer.');
        }
    }

    /**
     * Monotonic per-generator ordering sequence: the 48-bit millisecond timestamp prefix of the UUIDv7 event id.
     */
    private static function orderingSeqOf(string $uuidV7): int
    {
        return max(1, (int) hexdec(substr(str_replace('-', '', $uuidV7), 0, 12)));
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }

    private static function invalid(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Internal,
            errorCode: 'entities.invalid_lifecycle_event',
            detail: $detail,
        );
    }
}
