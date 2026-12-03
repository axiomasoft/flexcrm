<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabResourceFormatter;
use FlexCrm\Modules\Collab\Application\Dtos\QueueDocxExchangeInput;
use FlexCrm\Modules\Collab\Application\Exchange\Actions\QueueDocxExchangeAction as LegacyQueueDocxExchangeAction;
use FlexCrm\Modules\Collab\Domain\Exchange\UnsafeDocx;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

#[Operation(id: 'collab.docx.export', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Queue a DOCX export job for a document')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/{id}/docx/export', successStatus: 202)]
#[RequiresPermission('files.document.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class QueueDocxExchangeAction
{
    public function __construct(
        private LegacyQueueDocxExchangeAction $queue,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] QueueDocxExchangeInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $key = $ctx->idempotencyKey ?? $in->idempotencyKey;
        if (!is_string($key) || preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $key) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'validation_failed', 'Idempotency-Key header is required.', httpStatusOverride: 422);
        }
        $exec = $this->executionScope ?? throw new DomainProblem(ProblemCategory::Authorization, 'files_scope_required', 'Files request scope is required.', httpStatusOverride: 403);

        try {
            $job = $this->queue->execute($exec->scope, $exec->actor, $in->id, $key, $in->docxBytes);
        } catch (UnsafeDocx $failure) {
            throw new UnprocessableEntityHttpException($failure->getMessage());
        } catch (UploadRefusal $failure) {
            throw new HttpException($failure->status, $failure->problem);
        }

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
