<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Controllers;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Services\MessengerAttachments;
use FlexCrm\Modules\Messenger\Domain\AttachmentUpload;
use FlexCrm\Modules\Messenger\Presentation\Http\Requests\MessengerRequest;
use FlexCrm\Modules\Messenger\Presentation\Http\Resources\AttachmentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final readonly class AttachmentController
{
    public function __construct(private MessengerAttachments $attachments) {}

    public function store(MessengerRequest $request, string $channel): JsonResponse
    {
        if ($request->isJson()) {
            $id = $this->attachments->bindChannel($request->access(), strtolower($channel),
                strtolower($request->validated('message_id')), MessengerRequest::reference($request, false));

            return new JsonResponse(['id' => $id], 201, ['Cache-Control' => 'private, no-store']);
        }
        $file = $request->file('file');
        $path = $file instanceof \Illuminate\Http\UploadedFile ? $file->getRealPath() : false;
        if ($path === false) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.unreadable_upload', 'Uploaded file is unreadable.');
        }

        $voice = $request->boolean('voice');
        $id = $this->attachments->upload($request->access(), new AttachmentUpload(
            strtolower($request->validated('operation_id')), strtolower($channel),
            strtolower($request->validated('message_id')), $path, $voice,
        ));

        return (new AttachmentResource($id))->response()->setStatusCode($voice ? 202 : 201);
    }

    public function show(MessengerRequest $request, string $attachment): Response|JsonResponse
    {
        $access = $request->access();
        $reference = $this->attachments->channelReference($access, strtolower($attachment));
        if ($reference !== null) {
            return new JsonResponse($reference, headers: ['Cache-Control' => 'private, no-store']);
        }
        $pointer = $this->attachments->authorizeDownload($access, strtolower($attachment));

        // Nginx serves the bytes and determines whether the client range produces a 206 or 416.
        return response('', 200, [
            'X-Accel-Redirect' => '/_internal_files/'.$pointer->objectKey($access->scope->accountId),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment',
        ]);
    }
}
