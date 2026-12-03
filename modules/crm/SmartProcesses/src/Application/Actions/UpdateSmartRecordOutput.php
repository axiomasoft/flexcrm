<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

final readonly class UpdateSmartRecordOutput
{
    /**
     * @param list<string> $_fls_masked_fields
     */
    public function __construct(
        public string $recordId,
        public string $entityTypeKey,
        public string $title,
        public string $ownerUserId,
        public string $customFieldsJson,
        public int $version,
        public array $_fls_masked_fields = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function customFields(): array
    {
        $decoded = json_decode($this->customFieldsJson, true, 64, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
