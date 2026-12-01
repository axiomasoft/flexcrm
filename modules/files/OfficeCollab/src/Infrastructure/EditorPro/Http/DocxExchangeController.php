<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\OfficeCollab\Application\Exchange\Actions\QueueDocxExchangeAction;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxArtifactStore;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\UnsafeDocx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class DocxExchangeController
{
    public function __construct(private QueueDocxExchangeAction $queue, private DocxExchangeJobs $jobs, private DocxArtifactStore $artifacts) {}

    public function store(QueueDocxRequest $request, string $id): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        try {
            $job = $this->queue->execute($scope, $actor, $id, $request->validated('idempotency_key'), $request->docx());
        } catch (UnsafeDocx $failure) {
            throw new UnprocessableEntityHttpException($failure->getMessage());
        } catch (UploadRefusal $failure) {
            throw new HttpException($failure->status, $failure->problem);
        }

        return DocxJobResource::make($job)->response()->setStatusCode(202)->withHeaders([
            'Location' => route('files.editor-pro.docx.status', ['id' => $id, 'job' => $job->id]),
            'Cache-Control' => 'no-store',
        ]);
    }

    public function show(Request $request, string $id, string $job): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $entry = $this->jobs->status($scope, $actor, $id, $job);

        return DocxJobResource::make($entry)->response()->withHeaders(['Cache-Control' => 'no-store']);
    }

    public function download(Request $request, string $id, string $job): Response
    {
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
}
