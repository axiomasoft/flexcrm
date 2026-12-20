<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Presentation\Streaming;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\Collab\Application\Dtos\CollabResourceFormatter;
use FlexCrm\Modules\Collab\Application\Exchange\Actions\QueueDocxExchangeAction;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxArtifactStore;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Modules\Collab\Domain\Exchange\UnsafeDocx;
use FlexCrm\Modules\Collab\Presentation\Streaming\Requests\QueueDocxUploadRequest;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class DownloadDocxArtifactController
{
    public function __construct(
        private QueueDocxExchangeAction $queue,
        private DocxExchangeJobs $jobs,
        private DocxArtifactStore $artifacts,
        private ?DatabaseManager $database = null,
    ) {}

    public function import(QueueDocxUploadRequest $request, string $id): JsonResponse
    {
        $this->assertIdleTransaction();
        [$scope, $actor] = RequireFilesScope::resolve($request);
        try {
            $job = $this->queue->execute($scope, $actor, $id, $request->validated('idempotency_key'),
                $actor instanceof FilesDrivePrincipal ? $actor->docxImportBytes() : $request->docx());
        } catch (UnsafeDocx $failure) {
            throw new UnprocessableEntityHttpException($failure->getMessage());
        } catch (UploadRefusal $failure) {
            throw new HttpException($failure->status, $failure->problem);
        }

        return new JsonResponse(['data' => CollabResourceFormatter::docxJob($job)], 202, [
            'Location' => '/api/v1/docs/'.$id.'/docx/jobs/'.$job->id,
            'Cache-Control' => 'no-store',
        ]);
    }

    public function download(Request $request, string $id, string $job): Response
    {
        $this->assertIdleTransaction();
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $entry = $this->jobs->status($scope, $actor, $id, $job);
        if (!in_array($entry->state, ['preview_ready', 'completed'], true) || $entry->output === null) {
            throw new ConflictHttpException('The DOCX artifact is not ready.');
        }

        $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($entry->kind === 'export') {
            $headers += [
                'Content-Type' => QueueDocxExchangeAction::MIME,
                'Content-Disposition' => 'attachment; filename="document.docx"',
            ];
        } else {
            $headers['Content-Type'] = 'application/json';
        }

        return new Response($this->artifacts->read($scope, $entry->output), 200, $headers);
    }

    private function assertIdleTransaction(): void
    {
        if ($this->database !== null && $this->database->connection('pgsql')->transactionLevel() !== 0) {
            throw new ServiceUnavailableHttpException(null, 'DOCX streaming requires DB::transactionLevel() === 0.');
        }
    }
}
