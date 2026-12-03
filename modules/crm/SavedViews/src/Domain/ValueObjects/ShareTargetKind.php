<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\ValueObjects;

/**
 * Principal target kinds supported in `views.saved_view_shares`.
 */
enum ShareTargetKind: string
{
    case Role = 'role';
    case Department = 'department';
    case User = 'user';
    case Company = 'company';
}
