<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

final readonly class ResolveInboundConversationInput
{
    public function __construct(
        public string $channelType,
        public string $externalThreadKey,
        public string $receivedAt,
        public ?string $externalChannelId = null,
        public ?string $chatomChannelId = null,
        public ?string $email = null,
        public ?string $phone = null,
    ) {}
}

final readonly class ResolveInboundConversationOutput
{
    public function __construct(
        public string $conversationId,
        public string $status,
        public bool $reopened,
        public bool $needsDisambiguation = false,
    ) {}
}

final readonly class EntityReferenceInput
{
    public function __construct(
        public string $entityType,
        public string $entityId,
    ) {}
}

final readonly class CheckEntitiesExistBatchInput
{
    /**
     * @param list<EntityReferenceInput> $refs
     */
    public function __construct(
        public array $refs,
    ) {}
}

final readonly class CheckEntitiesExistBatchOutput
{
    /**
     * @param list<string> $existingIds
     * @param list<string> $orphanedIds
     */
    public function __construct(
        public array $existingIds,
        public array $orphanedIds,
    ) {}
}

final readonly class ClaimConversationInput
{
    public function __construct(
        public ?string $conversationId = null,
        public ?string $departmentId = null,
        public ?int $version = null,
    ) {}
}

final readonly class ClaimConversationOutput
{
    public function __construct(
        public bool $claimed,
        public ?string $conversationId = null,
        public ?string $status = null,
        public ?string $assignedUserId = null,
        public ?int $version = null,
        public ?string $queueDepartmentId = null,
    ) {}
}
