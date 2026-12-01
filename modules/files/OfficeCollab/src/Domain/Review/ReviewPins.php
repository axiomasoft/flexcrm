<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Review;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Data\Page;
use Vaulter\EditorPro\Review\Data\RevisionPinData;

interface ReviewPins
{
    /** @return Page<RevisionPinData> */
    public function page(ScopeContext $scope, Authorizable $actor, string $node, ListOptions $options): Page;

    public function pin(ScopeContext $scope, Authorizable $actor, string $node, string $revision): RevisionPinData;

    public function unpin(ScopeContext $scope, Authorizable $actor, string $node, string $revision): void;
}
