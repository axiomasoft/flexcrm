<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Pure role contract for cross-module entity relation persistence (`entities.entity_relations` via Wire `entities.relations.link`).
 */
interface EntityRelationGateway
{
    /**
     * Links two entities via `entities.relations.link`. Must NEVER perform network I/O inside an open DB transaction (S04):
     * when executed outside a transaction, invokes Wire with `WireDeadlineBudget >= 201ms`; when inside a transaction,
     * persists a transactional outbox intent for asynchronous reconciliation.
     *
     * @param array<string, string|int|bool|null> $metadata
     * @return array{dispatched_via: string, relation_kind: string, changed: bool}
     */
    #[\NoDiscard]
    public function linkRelation(
        string $companyId,
        string $sourceType,
        string $sourceId,
        string $targetType,
        string $targetId,
        string $relationKind,
        array $metadata,
        OperationContext $ctx,
    ): array;
}
