<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterQuerySpec;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewType;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewVisibility;
use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * SavedView domain entity backed by `views.saved_views`.
 *
 * @phpstan-import-type SavedViewRecord from SavedViewRepository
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

    /**
     * @param SavedViewRecord $record
     */
    #[\NoDiscard]
    public static function fromRecord(array $record): self
    {
        return new self(
            id: $record['id'],
            companyId: $record['company_id'],
            entityType: EntityTypeKey::fromString($record['entity_type']),
            ownerUserId: $record['owner_user_id'],
            title: $record['title'],
            viewType: ViewType::from($record['view_type']),
            visibility: ViewVisibility::from($record['visibility']),
            creatorTimezone: $record['creator_timezone'],
            filterAst: $record['filter_ast'],
            sortSpec: $record['sort_spec'],
            displayFields: $record['display_fields'],
            version: $record['version'],
            createdAt: $record['created_at'],
            updatedAt: $record['updated_at'],
        );
    }

    /**
     * @return SavedViewRecord
     */
    #[\NoDiscard]
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->companyId,
            'entity_type' => $this->entityType->value,
            'owner_user_id' => $this->ownerUserId,
            'title' => $this->title,
            'view_type' => $this->viewType->value,
            'visibility' => $this->visibility->value,
            'creator_timezone' => $this->creatorTimezone,
            'filter_ast' => $this->filterAst,
            'sort_spec' => $this->sortSpec,
            'display_fields' => $this->displayFields,
            'version' => $this->version,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }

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
