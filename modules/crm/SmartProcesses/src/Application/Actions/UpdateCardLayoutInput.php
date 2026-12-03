<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

/**
 * Input DTO for `constructors.layouts.update` (`constructors_update_card_layout`).
 *
 * Uses `targetRoleId` (never `activeRoleId`) to respect S11 boundary schema rules.
 */
final readonly class UpdateCardLayoutInput
{
    /**
     * @param list<string> $kanbanPreviewFields
     * @param list<string> $quickCreateFields
     * @param list<string> $guestSafeFields
     */
    public function __construct(
        public string $entityType,
        public ?string $pipelineId = null,
        public ?string $targetRoleId = null,
        public string $tabsSchemaJson = '[]',
        public array $kanbanPreviewFields = [],
        public array $quickCreateFields = [],
        public array $guestSafeFields = [],
    ) {}

    /**
     * @param list<array<string, mixed>> $tabsSchema
     * @param list<string> $kanbanPreviewFields
     * @param list<string> $quickCreateFields
     * @param list<string> $guestSafeFields
     */
    #[\NoDiscard]
    public static function fromSchema(
        string $entityType,
        array $tabsSchema = [],
        array $kanbanPreviewFields = [],
        array $quickCreateFields = [],
        array $guestSafeFields = [],
        ?string $pipelineId = null,
        ?string $targetRoleId = null,
    ): self {
        return new self(
            entityType: $entityType,
            pipelineId: $pipelineId,
            targetRoleId: $targetRoleId,
            tabsSchemaJson: json_encode($tabsSchema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            kanbanPreviewFields: $kanbanPreviewFields,
            quickCreateFields: $quickCreateFields,
            guestSafeFields: $guestSafeFields,
        );
    }
}
