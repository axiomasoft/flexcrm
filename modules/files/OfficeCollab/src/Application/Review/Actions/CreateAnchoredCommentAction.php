<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Application\Review\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewComments;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\EditorPro\Review\Data\AddAnchoredCommentInput;
use Vaulter\EditorPro\Review\Data\AnchoredCommentData;
use Vaulter\EditorPro\Review\Data\CommentAnchorInput;

final readonly class CreateAnchoredCommentAction
{
    public function __construct(private ReviewComments $comments) {}

    public function execute(ScopeContext $scope, Authorizable $actor, string $node, string $key, string $body, CommentAnchorInput $anchor): AnchoredCommentData
    {
        return $this->comments->add($scope, $actor, $node, $key, new AddAnchoredCommentInput($body, anchor: $anchor));
    }
}
