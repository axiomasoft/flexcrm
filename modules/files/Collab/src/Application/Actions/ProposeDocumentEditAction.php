<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabResourceFormatter;
use FlexCrm\Modules\Collab\Application\Dtos\ProposeDocumentEditInput;
use FlexCrm\Modules\Collab\Application\Review\Actions\ProposeSuggestionAction;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

#[Operation(id: 'collab.suggestions.store', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Propose a tracked edit suggestion on a document')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/{id}/suggestions', successStatus: 201)]
#[ExposeMcp(name: 'files_propose_document_edit', description: 'Propose a tracked suggestion edit on an office document.')]
#[RequiresPermission('files.document.suggest')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class ProposeDocumentEditAction
{
    private const string LOWER_UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const array KINDS = ['text', 'mark_change', 'attr_change', 'block_split', 'block_join', 'list_change', 'table_change'];

    public function __construct(
        private ProposeSuggestionAction $propose,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute('id', 'documentId')] ProposeDocumentEditInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        if (
            preg_match(self::LOWER_UUID, $in->id) !== 1
            || ($in->groupId !== null && preg_match(self::LOWER_UUID, $in->groupId) !== 1)
            || $in->generation < 0
            || $in->basePosition < 0
            || $in->schemaVersion < 1 || $in->schemaVersion > 2147483647
            || !in_array($in->kind, self::KINDS, true)
            || $in->blockId === '' || mb_strlen($in->blockId) > 255
            || ($in->kind === 'text' && ($in->fromUtf16 === null || $in->fromUtf16 < 0 || $in->toUtf16 === null || $in->toUtf16 < 0))
            || ($in->before !== null && mb_strlen($in->before) > 16384)
            || ($in->after !== null && mb_strlen($in->after) > 16384)
            || count($in->selector) > 32
            || count($in->payload) > 32
        ) {
            throw new DomainProblem(ProblemCategory::Validation, 'validation_failed', 'Invalid suggestion payload.', httpStatusOverride: 422);
        }

        $exec = $this->executionScope ?? throw new DomainProblem(ProblemCategory::Authorization, 'files_scope_required', 'Files request scope is required.', httpStatusOverride: 403);
        $data = array_filter([
            'id' => $in->id,
            'group_id' => $in->groupId,
            'generation' => $in->generation,
            'base_position' => $in->basePosition,
            'schema_version' => $in->schemaVersion,
            'kind' => $in->kind,
            'block_id' => $in->blockId,
            'from_utf16' => $in->fromUtf16,
            'to_utf16' => $in->toUtf16,
            'before' => $in->before,
            'after' => $in->after,
            'selector' => $in->selector,
            'payload' => $in->payload,
        ], static fn (mixed $v): bool => $v !== null);

        try {
            $proposal = $this->propose->execute($exec->scope, $exec->actor, $in->documentId, $data);
        } catch (InvalidArgumentException $failure) {
            throw new UnprocessableEntityHttpException($failure->getMessage());
        }

        return new CollabPayloadOutput(
            payload: ['data' => CollabResourceFormatter::suggestion($proposal)],
            statusCode: 201,
            headers: ['ETag' => $proposal->etag()],
        );
    }
}
