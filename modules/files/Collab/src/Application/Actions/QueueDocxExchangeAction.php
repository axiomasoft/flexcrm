<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabResourceFormatter;
use FlexCrm\Modules\Collab\Application\Dtos\QueueDocxExchangeInput;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxExchangeDispatcher;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.docx.export', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Queue a DOCX export job for a document')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/{id}/docx/export', successStatus: 202)]
#[RequiresPermission('files.document.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class QueueDocxExchangeAction
{
    public function __construct(
        private DocxExchangeDispatcher $dispatcher,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] QueueDocxExchangeInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $key = $ctx->idempotencyKey ?? $in->idempotencyKey;
        if (!is_string($key) || preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $key) !== 1) {
            throw CollabProblems::validation('Idempotency-Key header is required.');
        }
        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        $job = $this->dispatcher->queue($exec->scope, $exec->actor, $in->id, $key, $in->docxBytes);

        return new CollabPayloadOutput(
            payload: ['data' => CollabResourceFormatter::docxJob($job)],
            statusCode: 202,
            headers: [
                'Location' => '/api/v1/docs/'.$in->id.'/docx/jobs/'.$job->id,
                'Cache-Control' => 'no-store',
            ],
        );
    }
}
