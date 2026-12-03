<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

/**
 * SavedView visibility scope (`private` owner-only vs `shared` via saved_view_shares).
 */
enum ViewVisibility: string
{
    case Private = 'private';
    case Shared = 'shared';
}
