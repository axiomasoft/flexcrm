<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\EditorPro\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\Collab\Domain\Review\ReviewPins;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Connection;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Data\Page;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\Drive\Models\Node;
use Vaulter\EditorPro\Review\Data\PinRevisionInput;
use Vaulter\EditorPro\Review\Data\RevisionPinData;
use Vaulter\EditorPro\Review\Enums\PinReason;
use Vaulter\EditorPro\Review\ReviewManager;

final readonly class VaulterReviewPins implements ReviewPins
{
    public function __construct(
        private EditorDocumentSession $session,
        private DocumentsManager $documents,
        private ReviewManager $review,
        private LegalHoldRepository $holds,
    ) {}

    public function page(ScopeContext $scope, Authorizable $actor, string $node, ListOptions $options): Page
    {
        return $this->session->run($scope, $actor, $node, Ability::View, OperationKind::Metadata,
            fn (Connection $db, DriveHandle $drive): Page => $this->review->pins($drive)->page($node, $options));
    }

    public function pin(ScopeContext $scope, Authorizable $actor, string $node, string $revision): RevisionPinData
    {
        return $this->session->run($scope, $actor, $node, Ability::Edit, OperationKind::Mutation,
            fn (Connection $db, DriveHandle $drive): RevisionPinData => $this->review->pins($drive)->pin($node, $revision, new PinRevisionInput(reason: PinReason::ReviewBase)));
    }

    public function unpin(ScopeContext $scope, Authorizable $actor, string $node, string $revision): void
    {
        $this->session->run($scope, $actor, $node, Ability::Edit, OperationKind::Mutation, function (Connection $db, DriveHandle $drive, Node $row) use ($node, $revision): void {
            $this->documents->in($drive)->lockForRelatedWrite($node);
            if ($this->holds->blocksDeletion((string) $row->tenant_id, (string) $row->drive_id, [$node])) {
                throw new HttpException(423, 'A legal hold protects this revision.');
            }

            $this->review->pins($drive)->unpin($node, $revision);
        });
    }
}
