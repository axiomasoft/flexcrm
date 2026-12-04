<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Tombstone redirect from a merged source counterparty UUID to its surviving target UUID (`sales.merge_redirects`).
 */
final readonly class MergeRedirect
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $entityKind,
        public string $sourceId,
        public string $targetId,
        public string $mergeOperationId,
        public string $mergedByActorId,
        public ?string $mergedAt = null,
    ) {
        if ($sourceId === $targetId) {
            throw SalesProblems::invalidInput('Merge redirect source_id and target_id must differ.');
        }

        if (! in_array($entityKind, ['company', 'contact'], true)) {
            throw SalesProblems::invalidInput('MergeRedirect entity_kind must be company or contact.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        return new self(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            entityKind: (string) $row['entity_kind'],
            sourceId: (string) $row['source_id'],
            targetId: (string) $row['target_id'],
            mergeOperationId: (string) $row['merge_operation_id'],
            mergedByActorId: (string) $row['merged_by_actor_id'],
            mergedAt: isset($row['merged_at']) && is_string($row['merged_at']) ? $row['merged_at'] : null,
        );
    }
}
