<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Domain\Contracts;

use FlexCrm\Sdk\Entity\EntityRef;

/**
 * Persistence port of the polymorphic relation graph `entities.entity_relations` (ADR-N12).
 *
 * `link()` / `unlink()` persist the edge AND append the canonical `core.entity.updated.v1` outbox events for both
 * ends inside the caller's tenant transaction (transactional outbox, S05/S06): there is never a committed edge
 * without its event, nor an event without its edge. 0 cross-schema FKs: endpoint integrity is reconciled through
 * the EntityAuthority `exists_batch` Wire contract.
 *
 * @phpstan-type EntityRelationRecord array{
 *     id: string,
 *     company_id: string,
 *     source_type: string,
 *     source_id: string,
 *     target_type: string,
 *     target_id: string,
 *     relation_kind: string,
 *     metadata: array<string, mixed>,
 *     relation_state: string,
 *     created_by_actor_id: string,
 *     created_at: string
 * }
 * @phpstan-type EntityRelationEdge array{
 *     company_id: string,
 *     source_type: string,
 *     source_id: string,
 *     target_type: string,
 *     target_id: string,
 *     relation_kind: string,
 *     metadata: array<string, mixed>,
 *     created_by_actor_id: string
 * }
 * @phpstan-type LifecycleEventContext array{
 *     account_id: string,
 *     company_id: string,
 *     actor_id: string,
 *     active_role_id: ?string,
 *     traceparent: string,
 *     operation_id: string
 * }
 */
interface EntityRelationRepository
{
    public const string DIRECTION_OUTGOING = 'outgoing';
    public const string DIRECTION_INCOMING = 'incoming';
    public const string DIRECTION_BOTH = 'both';

    /**
     * Upserts the edge (re-activating an archived one). `changed = false` means the active edge already existed
     * and no event was published.
     *
     * @param EntityRelationEdge $edge
     * @param LifecycleEventContext $eventContext
     * @return array{relation: EntityRelationRecord, changed: bool}
     */
    public function link(array $edge, array $eventContext): array;

    /**
     * Archives the active edge of the company. Returns the archived record or null when no active edge matched.
     *
     * @param LifecycleEventContext $eventContext
     * @return EntityRelationRecord|null
     */
    public function unlink(string $companyId, string $relationId, array $eventContext): ?array;

    /**
     * Keyset-paginated (`id > $afterId`, UUIDv7 order) active edges touching the anchor entity.
     *
     * @return list<EntityRelationRecord>
     */
    public function listFor(string $companyId, EntityRef $anchor, string $direction, int $limit, ?string $afterId = null): array;
}
