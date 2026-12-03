<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\ValueObjects;

/**
 * Immutable sanitization outcome for a shared `SavedView` under the viewer's FLS policy (`ADR-N19`, S05 §3.3 & §3.5).
 *
 * - `Hidden` columns are silently dropped (`droppedRestrictedViewColumns`).
 * - `Masked` columns remain visible in the table in masked form (`maskedColumns`).
 * - `Hidden`/`Masked` sort keys are silently dropped (`droppedRestrictedSorts`) and replaced
 *   with deterministic fallback `ORDER BY id DESC` when no permitted sort key remains.
 */
final readonly class SavedViewSanitizationResult
{
    public const string FALLBACK_ORDER_BY_SQL = 'id DESC';

    /**
     * @param string $entityType Canonical entity type key.
     * @param list<string> $columns Remaining visible display columns (`ReadWrite`, `ReadOnly`, `Masked`).
     * @param list<array{field: string, direction: string}> $sorts Remaining safe sort clauses (or fallback `[['field' => 'id', 'direction' => 'DESC']]`).
     * @param string $orderBySql Compiled ORDER BY fragment (e.g. `id DESC`).
     * @param int $droppedRestrictedViewColumns Number of `Hidden` columns silently removed.
     * @param int $droppedRestrictedSorts Number of `Hidden`/`Masked` sort clauses silently removed.
     * @param list<string> $droppedColumnKeys Field keys of silently removed `Hidden` columns.
     * @param list<string> $droppedSortKeys Field keys of silently removed `Hidden`/`Masked` sorts.
     * @param list<string> $maskedColumns Columns retained in the view that must be server-side masked.
     * @param bool $usedFallbackSort True when restricted sorts were replaced with fallback `ORDER BY id DESC`.
     */
    public function __construct(
        public string $entityType,
        public array $columns,
        public array $sorts,
        public string $orderBySql,
        public int $droppedRestrictedViewColumns,
        public int $droppedRestrictedSorts,
        public array $droppedColumnKeys,
        public array $droppedSortKeys,
        public array $maskedColumns,
        public bool $usedFallbackSort,
    ) {}
}
