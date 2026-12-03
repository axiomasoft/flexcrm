<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabResourceFormatter;
use FlexCrm\Modules\Collab\Application\Dtos\DecideDocumentSuggestionInput;
use FlexCrm\Modules\Collab\Domain\Review\ReviewSuggestions;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.suggestions.decide', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Accept or reject a tracked edit suggestion')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/{id}/suggestions/{suggestion}/accept')]
#[RequiresPermission('files.document.edit')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class DecideDocumentSuggestionAction
{
    private const string LOWER_UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    public function __construct(
        private ReviewSuggestions $suggestions,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DecideDocumentSuggestionInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        if ($in->generation < 0
            || $in->version < 1 || $in->version > 2147483647
            || preg_match(self::LOWER_UUID, $in->commandId) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'validation_failed', 'Invalid suggestion decision input.', httpStatusOverride: 422);
        }

        $exec = $this->executionScope ?? throw new DomainProblem(ProblemCategory::Authorization, 'files_scope_required', 'Files request scope is required.', httpStatusOverride: 403);
        $accept = $in->accept ?? ($exec->routeName === 'files.editor-pro.suggestions.accept');
        $decision = $this->suggestions->decide(
            $exec->scope,
            $exec->actor,
            $in->id,
            $in->suggestion,
            $in->generation,
            $in->version,
            $in->commandId,
            $accept,
        );

        return new CollabPayloadOutput(
            payload: ['data' => CollabResourceFormatter::suggestion($decision)],
            statusCode: $decision->isPendingJournal() ? 202 : 200,
            headers: ['ETag' => $decision->etag()],
        );
    }
}
