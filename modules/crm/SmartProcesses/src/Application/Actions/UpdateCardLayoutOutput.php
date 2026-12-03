<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

final readonly class UpdateCardLayoutOutput
{
    /**
     * @param list<string> $kanbanPreviewFields
     * @param list<string> $quickCreateFields
     * @param list<string> $guestSafeFields
     */
    public function __construct(
        public string $layoutId,
        public string $entityType,
        public ?string $pipelineId,
        public ?string $targetRoleId,
        public string $tabsSchemaJson,
        public array $kanbanPreviewFields,
        public array $quickCreateFields,
        public array $guestSafeFields,
    ) {}
}
