<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Omnichannel inbox binding mapping an external thread to a Sales conversation/request (`sales.inbox_bindings`).
 */
final readonly class InboxBinding
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $channel,
        public string $threadKey,
        public string $conversationId,
        public ?string $externalChannelId = null,
        public ?string $targetEntityType = null,
        public ?string $targetEntityId = null,
        public string $status = 'active',
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {
        if (trim($channel) === '' || trim($threadKey) === '') {
            throw SalesProblems::invalidInput('InboxBinding channel and thread_key must not be empty.');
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
            channel: (string) $row['channel'],
            threadKey: (string) $row['thread_key'],
            conversationId: (string) $row['conversation_id'],
            externalChannelId: isset($row['external_channel_id']) && is_string($row['external_channel_id']) ? $row['external_channel_id'] : null,
            targetEntityType: isset($row['target_entity_type']) && is_string($row['target_entity_type']) ? $row['target_entity_type'] : null,
            targetEntityId: isset($row['target_entity_id']) && is_string($row['target_entity_id']) ? $row['target_entity_id'] : null,
            status: (string) ($row['status'] ?? 'active'),
            createdAt: isset($row['created_at']) && is_string($row['created_at']) ? $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && is_string($row['updated_at']) ? $row['updated_at'] : null,
        );
    }
}
