<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

final readonly class CreateProjectFromTemplateInput
{
    /**
     * @param list<string> $enabledFeatures
     * @param list<string> $seedFolders
     */
    public function __construct(
        public string $code,
        public string $title,
        public string $kind = 'project',
        public string $visibility = 'private',
        public ?string $templateKey = null,
        public array $enabledFeatures = [],
        public string $scrumConfigJson = '{}',
        public string $customFieldsJson = '{}',
        public array $seedFolders = [],
    ) {}
}
