<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedViewShare;

final readonly class GetSavedViewOutput
{
    /**
     * @param list<string> $displayFields
     * @param list<array<string, string|int|bool|null>> $shares
     */
    public function __construct(
        public string $viewId,
        public string $entityType,
        public string $ownerUserId,
        public string $title,
        public string $viewType,
        public string $visibility,
        public string $creatorTimezone,
        public string $filterAstJson,
        public string $sortSpecJson,
        public array $displayFields,
        public int $version,
        public array $shares = [],
    ) {}

    /**
     * @param list<SavedViewShare> $shares
     */
    #[\NoDiscard]
    public static function fromEntity(SavedView $view, array $shares = []): self
    {
        return new self(
            viewId: $view->id,
            entityType: $view->entityType->value,
            ownerUserId: $view->ownerUserId,
            title: $view->title,
            viewType: $view->viewType->value,
            visibility: $view->visibility->value,
            creatorTimezone: $view->creatorTimezone,
            filterAstJson: json_encode($view->filterAst, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            sortSpecJson: json_encode($view->sortSpec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            displayFields: $view->displayFields,
            version: $view->version,
            shares: array_map(
                static fn (SavedViewShare $share): array => [
                    'id' => $share->id,
                    'target_kind' => $share->targetKind->value,
                    'target_ref' => $share->targetRef,
                    'can_edit' => $share->canEdit,
                ],
                $shares,
            ),
        );
    }
}
