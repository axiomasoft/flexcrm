<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Sales activity entity (`sales.activities`).
 */
final readonly class Activity
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $entityType,
        public string $entityId,
        public string $actorId,
        public string $activityKind,
        public string $subject,
        public array $payload = [],
        public ?string $dueAt = null,
        public ?string $completedAt = null,
        public ?string $createdAt = null,
    ) {
        if (trim($subject) === '' || trim($activityKind) === '') {
            throw SalesProblems::invalidInput('Activity kind and subject must not be empty.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        $payload = $row['payload'] ?? [];
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        return new self(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            entityType: (string) $row['entity_type'],
            entityId: (string) $row['entity_id'],
            actorId: (string) ($row['actor_id'] ?? ''),
            activityKind: (string) ($row['activity_kind'] ?? $row['kind'] ?? ''),
            subject: (string) ($row['subject'] ?? $row['title'] ?? ''),
            payload: is_array($payload) ? $payload : [],
            dueAt: isset($row['due_at']) && is_string($row['due_at']) ? $row['due_at'] : null,
            completedAt: isset($row['completed_at']) && is_string($row['completed_at']) ? $row['completed_at'] : null,
            createdAt: isset($row['created_at']) && is_string($row['created_at']) ? $row['created_at'] : null,
        );
    }
}
