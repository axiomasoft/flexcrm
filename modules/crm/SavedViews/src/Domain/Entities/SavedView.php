<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\FilterQuerySpec;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewType;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewVisibility;
use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * SavedView domain entity backed by `views.saved_views`.
 */
final readonly class SavedView
{
    /**
     * @param array<string, mixed> $filterAst
     * @param list<array<string, mixed>> $sortSpec
     * @param list<string> $displayFields
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public EntityTypeKey $entityType,
        public string $ownerUserId,
        public string $title,
        public ViewType $viewType,
        public ViewVisibility $visibility,
        public string $creatorTimezone,
        public array $filterAst,
        public array $sortSpec,
        public array $displayFields,
        public int $version,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}

    #[\NoDiscard]
    public function toFilterQuerySpec(): FilterQuerySpec
    {
        return FilterQuerySpec::fromArrays(
            filterAst: $this->filterAst,
            sortSpec: $this->sortSpec,
            displayFields: $this->displayFields,
            creatorTimezone: $this->creatorTimezone,
        );
    }

    #[\NoDiscard]
    public function isOwnedBy(string $userId): bool
    {
        return strtolower($this->ownerUserId) === strtolower($userId);
    }

    #[\NoDiscard]
    public function isShared(): bool
    {
        return $this->visibility === ViewVisibility::Shared;
    }
}
