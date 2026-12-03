<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

/**
 * Input DTO for `smart_process.records.update` (`sp_update_record`, OCC versioned).
 */
final readonly class UpdateSmartRecordInput
{
    public function __construct(
        public string $typeSlug,
        public string $recordId,
        public int $expectedVersion,
        public ?string $title = null,
        public ?string $ownerUserId = null,
        public string $customFieldsPatchJson = '{}',
    ) {}

    /**
     * @param array<string, mixed> $customFieldsPatch
     */
    #[\NoDiscard]
    public static function fromPatch(
        string $typeSlug,
        string $recordId,
        int $expectedVersion,
        array $customFieldsPatch = [],
        ?string $title = null,
        ?string $ownerUserId = null,
    ): self {
        return new self(
            typeSlug: $typeSlug,
            recordId: $recordId,
            expectedVersion: $expectedVersion,
            title: $title,
            ownerUserId: $ownerUserId,
            customFieldsPatchJson: $customFieldsPatch === []
                ? '{}'
                : json_encode($customFieldsPatch, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
