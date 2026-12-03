<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Collab\Application\Dtos\ArchiveDocumentCommentInput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabResourceFormatter;
use FlexCrm\Modules\Collab\Domain\Review\ReviewComments;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.comments.archive', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Archive or unarchive an anchored review comment')]
#[ExposeRest(method: HttpMethod::PUT, path: '/api/v1/docs/{id}/comments/{comment}/archival')]
#[RequiresPermission('files.document.comment')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class ArchiveDocumentCommentAction
{
    public function __construct(
        private ReviewComments $comments,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] ArchiveDocumentCommentInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        if ($in->version < 0 || $in->version > 2147483647) {
            throw new DomainProblem(ProblemCategory::Validation, 'validation_failed', 'Invalid comment version.', httpStatusOverride: 422);
        }
        $exec = $this->executionScope ?? throw new DomainProblem(ProblemCategory::Authorization, 'files_scope_required', 'Files request scope is required.', httpStatusOverride: 403);
        $comment = $this->comments->setArchived($exec->scope, $exec->actor, $in->id, $in->comment, $in->version, $in->value);

        return new CollabPayloadOutput(['data' => CollabResourceFormatter::comment($comment)]);
    }
}
