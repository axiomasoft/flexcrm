<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Entities;

use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ShareTargetKind;
use InvalidArgumentException;

/**
 * SavedView sharing rule backed by `views.saved_view_shares`.
 *
 * @phpstan-import-type SavedViewShareRecord from SavedViewShareRepository
 */
final readonly class SavedViewShare
{
    public const string DEPARTMENT_LTREE_PATTERN = '/\A[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)*\z/';

    public function __construct(
        public string $id,
        public string $savedViewId,
        public string $companyId,
        public ShareTargetKind $targetKind,
        public string $targetRef,
        public bool $canEdit = false,
    ) {
        if (trim($targetRef) === '' || strlen($targetRef) > 256) {
            throw new InvalidArgumentException('SavedViewShare targetRef must be 1..256 non-empty bytes.');
        }

        if ($targetKind === ShareTargetKind::Department && preg_match(self::DEPARTMENT_LTREE_PATTERN, $targetRef) !== 1) {
            throw new InvalidArgumentException('SavedViewShare department targetRef must be a valid ltree path.');
        }
    }

    /**
     * @param SavedViewShareRecord $record
     */
    #[\NoDiscard]
    public static function fromRecord(array $record): self
    {
        return new self(
            id: $record['id'],
            savedViewId: $record['saved_view_id'],
            companyId: $record['company_id'],
            targetKind: ShareTargetKind::from($record['target_kind']),
            targetRef: $record['target_ref'],
            canEdit: $record['can_edit'],
        );
    }

    /**
     * @return SavedViewShareRecord
     */
    #[\NoDiscard]
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'saved_view_id' => $this->savedViewId,
            'company_id' => $this->companyId,
            'target_kind' => $this->targetKind->value,
            'target_ref' => $this->targetRef,
            'can_edit' => $this->canEdit,
        ];
    }
}
