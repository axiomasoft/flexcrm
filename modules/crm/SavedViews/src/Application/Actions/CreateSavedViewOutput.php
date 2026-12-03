<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;

final readonly class CreateSavedViewOutput
{
    /**
     * @param list<string> $displayFields
     */
    public function __construct(
        public string $viewId,
        public string $entityType,
        public string $title,
        public string $viewType,
        public string $visibility,
        public string $creatorTimezone,
        public string $filterAstJson,
        public string $sortSpecJson,
        public array $displayFields,
        public int $version,
    ) {}

    #[\NoDiscard]
    public static function fromEntity(SavedView $view): self
    {
        return new self(
            viewId: $view->id,
            entityType: $view->entityType->value,
            title: $view->title,
            viewType: $view->viewType->value,
            visibility: $view->visibility->value,
            creatorTimezone: $view->creatorTimezone,
            filterAstJson: json_encode($view->filterAst, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            sortSpecJson: json_encode($view->sortSpec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            displayFields: $view->displayFields,
            version: $view->version,
        );
    }
}
