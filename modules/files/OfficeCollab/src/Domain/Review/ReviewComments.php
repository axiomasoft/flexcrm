<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Review;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Data\Page;
use Vaulter\EditorPro\Review\Data\AddAnchoredCommentInput;
use Vaulter\EditorPro\Review\Data\AnchoredCommentData;

interface ReviewComments
{
    /** @return Page<AnchoredCommentData> */
    public function page(ScopeContext $scope, Authorizable $actor, string $node, ListOptions $options): Page;

    public function add(ScopeContext $scope, Authorizable $actor, string $node, string $key, AddAnchoredCommentInput $input): AnchoredCommentData;

    public function setArchived(ScopeContext $scope, Authorizable $actor, string $node, string $comment, int $version, bool $archived): AnchoredCommentData;

    public function setResolved(ScopeContext $scope, Authorizable $actor, string $node, string $comment, int $version, bool $resolved): AnchoredCommentData;
}
