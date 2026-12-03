<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\SavedView;

use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewVisibility as SavedViewVisibilityData;

interface SavedViewVisibility
{
    /** Resolve company-scoped visibility from the admitted authorities at Tx0. */
    public function resolve(PreparedAuthorization $authorization, SavedViewTarget $target): SavedViewVisibilityData;
}
