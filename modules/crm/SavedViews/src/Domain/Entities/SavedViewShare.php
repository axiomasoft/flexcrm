<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Entities;

use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ShareTargetKind;
use InvalidArgumentException;

/**
 * SavedView sharing rule backed by `views.saved_view_shares`.
 */
final readonly class SavedViewShare
{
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
    }
}
