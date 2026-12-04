<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Monthly-partitioned timeline entry (`sales.timeline_entries`, RANGE partitioned by `occurred_at`).
 */
final readonly class TimelineEntry
{
    /**
     * @param array<string, mixed> $payloadJson
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $entityType,
        public string $entityId,
        public ?string $actorId,
        public string $entryKind,
        public string $visibilityScope = 'internal_team',
        public array $payloadJson = [],
        public ?string $occurredAt = null,
    ) {
        if (trim($entryKind) === '' || trim($entityType) === '') {
            throw SalesProblems::invalidInput('Timeline entry_kind and entity_type must not be empty.');
        }

        if (! in_array($visibilityScope, ['public_to_record', 'internal_team', 'finance_restricted', 'private_author'], true)) {
            throw SalesProblems::invalidInput('Invalid timeline visibility_scope.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        $payload = $row['payload_json'] ?? [];
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        return new self(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            entityType: (string) $row['entity_type'],
            entityId: (string) $row['entity_id'],
            actorId: isset($row['actor_id']) && is_string($row['actor_id']) ? $row['actor_id'] : null,
            entryKind: (string) ($row['entry_kind'] ?? $row['entry_type'] ?? ''),
            visibilityScope: (string) ($row['visibility_scope'] ?? 'internal_team'),
            payloadJson: is_array($payload) ? $payload : [],
            occurredAt: isset($row['occurred_at']) && is_string($row['occurred_at']) ? $row['occurred_at'] : null,
        );
    }
}
