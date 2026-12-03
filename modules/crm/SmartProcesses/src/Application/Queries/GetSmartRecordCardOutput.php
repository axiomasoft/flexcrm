<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

final readonly class GetSmartRecordCardOutput
{
    /**
     * @param list<string> $kanbanPreviewFields
     * @param list<string> $quickCreateFields
     * @param list<string> $guestSafeFields
     * @param list<string> $_fls_masked_fields
     */
    public function __construct(
        public string $recordId,
        public string $entityTypeKey,
        public string $title,
        public ?string $pipelineId,
        public ?string $stageId,
        public string $ownerUserId,
        public int $version,
        public ?string $layoutId,
        public string $tabsSchemaJson,
        public string $fieldsJson,
        public array $kanbanPreviewFields,
        public array $quickCreateFields,
        public array $guestSafeFields,
        public array $_fls_masked_fields,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function fields(): array
    {
        $decoded = json_decode($this->fieldsJson, true, 64, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function tabs(): array
    {
        $decoded = json_decode($this->tabsSchemaJson, true, 64, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toCardArray(): array
    {
        return [
            'record_id' => $this->recordId,
            'entity_type_key' => $this->entityTypeKey,
            'title' => $this->title,
            'pipeline_id' => $this->pipelineId,
            'stage_id' => $this->stageId,
            'owner_user_id' => $this->ownerUserId,
            'version' => $this->version,
            'layout_id' => $this->layoutId,
            'tabs' => $this->tabs(),
            'fields' => $this->fields(),
            'kanban_preview_fields' => $this->kanbanPreviewFields,
            'quick_create_fields' => $this->quickCreateFields,
            'guest_safe_fields' => $this->guestSafeFields,
            '_fls_masked_fields' => $this->_fls_masked_fields,
        ];
    }
}
