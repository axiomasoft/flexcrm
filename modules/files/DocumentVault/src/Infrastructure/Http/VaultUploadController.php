<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Http;

use FlexCrm\Modules\DocumentVault\Application\Upload\Actions\CompleteTusUploadAction;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final readonly class VaultUploadController
{
    public function __construct(private CompleteTusUploadAction $complete) {}

    public function complete(Request $request): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $headers = ['Cache-Control' => 'private, no-store'];
        $upload = $request->input('upload_id');
        if (!is_string($upload) || !Str::isUuid($upload)) {
            return new JsonResponse(['code' => 'invalid_upload_id', 'retryable' => false], 422, $headers);
        }

        return new JsonResponse($this->complete->execute(new FilesScope($scope), $actor, $upload, (string) $request->header('Idempotency-Key')), 200, $headers);
    }
}
