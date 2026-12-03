<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

/**
 * Input DTO for `smart_process.records.create` (`sp_create_record`).
 *
 * `customFieldsJson` carries a JSON object keyed by `field_uid` (`f_...`).
 */
final readonly class CreateSmartRecordInput
{
    public function __construct(
        public string $typeSlug,
        public string $title,
        public string $customFieldsJson = '{}',
        public ?string $pipelineId = null,
        public ?string $stageId = null,
        public ?string $ownerUserId = null,
    ) {}

    /**
     * @param array<string, mixed> $customFields
     */
    #[\NoDiscard]
    public static function fromCustomFields(
        string $typeSlug,
        string $title,
        array $customFields = [],
        ?string $pipelineId = null,
        ?string $stageId = null,
        ?string $ownerUserId = null,
    ): self {
        return new self(
            typeSlug: $typeSlug,
            title: $title,
            customFieldsJson: $customFields === []
                ? '{}'
                : json_encode($customFields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            pipelineId: $pipelineId,
            stageId: $stageId,
            ownerUserId: $ownerUserId,
        );
    }
}
