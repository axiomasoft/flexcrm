<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\OfficeCollab\Application\Bridge\Services\PublishReviewBridge;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewComments;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Connection;
use LogicException;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Data\Page;
use Vaulter\Drive\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\EditorPro\Review\Data\AddAnchoredCommentInput;
use Vaulter\EditorPro\Review\Data\AnchoredCommentData;
use Vaulter\EditorPro\Review\ReviewManager;

final readonly class VaulterReviewComments implements ReviewComments
{
    public function __construct(private EditorDocumentSession $session, private ReviewManager $review, private PublishReviewBridge $bridge) {}

    public function page(ScopeContext $scope, Authorizable $actor, string $node, ListOptions $options): Page
    {
        return $this->session->run($scope, $actor, $node, Ability::View, OperationKind::Metadata,
            fn (Connection $db, DriveHandle $drive): Page => $this->review->comments($drive)->list($node, options: $options));
    }

    public function add(ScopeContext $scope, Authorizable $actor, string $node, string $key, AddAnchoredCommentInput $input): AnchoredCommentData
    {
        return $this->session->run($scope, $actor, $node, Ability::Comment, OperationKind::Mutation, function (Connection $db, DriveHandle $drive) use ($scope, $node, $key, $input): AnchoredCommentData {
            $comment = $this->review->comments($drive->withIdempotencyKey($key))->add($node, $input);
            $anchor = $comment->anchor ?? throw new LogicException('An anchored comment must have an anchor.');
            $unpublished = $db->table('files.v_document_comment_anchors')->where('tenant_id', $scope->scopeId)
                ->where('id', $anchor->id)->where('bridge_published', false)->update(['bridge_published' => true]);
            if ($unpublished === 1) {
                $this->bridge->execute($scope, $this->bridge->origin($scope), PublishReviewBridge::COMMENT_CREATED,
                    $node, $anchor->id, $anchor->quoteText, $anchor->version);
            }

            return $comment;
        });
    }

    public function setArchived(ScopeContext $scope, Authorizable $actor, string $node, string $comment, int $version, bool $archived): AnchoredCommentData
    {
        return $this->session->run($scope, $actor, $node, Ability::Comment, OperationKind::Mutation,
            fn (Connection $db, DriveHandle $drive): AnchoredCommentData => $this->review->comments($drive)->archive($node, $comment, $archived, $version));
    }

    public function setResolved(ScopeContext $scope, Authorizable $actor, string $node, string $comment, int $version, bool $resolved): AnchoredCommentData
    {
        return $this->session->run($scope, $actor, $node, Ability::Comment, OperationKind::Mutation,
            function (Connection $db, DriveHandle $drive) use ($node, $comment, $version, $resolved): AnchoredCommentData {
                $comments = $this->review->comments($drive);

                return $resolved ? $comments->resolve($node, $comment, $version) : $comments->reopen($node, $comment, $version);
            });
    }
}
