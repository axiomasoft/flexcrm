<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Modules\Collab\Application\Dtos\ArchiveDocumentCommentInput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Review\ReviewGateway;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.comments.archive', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Archive or unarchive an anchored review comment')]
#[ExposeRest(method: HttpMethod::PUT, path: '/api/v1/docs/{id}/comments/{comment}/archival')]
#[RequiresPermission('files.document.comment')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class ArchiveDocumentCommentAction
{
    public function __construct(
        private ReviewGateway $review,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] ArchiveDocumentCommentInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        if ($in->version < 0 || $in->version > 2147483647) {
            throw CollabProblems::validation('Invalid comment version.');
        }
        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        $comment = $this->review->setCommentArchived($exec->scope, $exec->actor, $in->id, $in->comment, $in->version, $in->value);

        return new CollabPayloadOutput(['data' => $comment]);
    }
}
