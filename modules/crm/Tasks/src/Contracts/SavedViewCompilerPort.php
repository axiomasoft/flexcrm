<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Contracts;

use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewCursor;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewQuery;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use Packman\Panels\SavedViews\Data\SavedQuery;

interface SavedViewCompilerPort
{
    /**
     * Compile at Tx0 using the entity's collection authorization. Execute the result under that authorization's Tx1 fence.
     *
     * @param array<string, array{id: string, type: 'text'|'num'|'ts'|'uuid'}> $indexedFields Trusted Strategy C mapping
     */
    public function compile(
        SavedQuery $view,
        SavedViewTarget $target,
        PreparedAuthorization $authorization,
        array $indexedFields = [],
        ?SavedViewCursor $cursor = null,
        int $limit = 50,
    ): SavedViewQuery;
}
