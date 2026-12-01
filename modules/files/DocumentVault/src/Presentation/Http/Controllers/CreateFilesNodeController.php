<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Vaulter\Documents\Http\Controllers\Documents\CreateDocumentController;
use Vaulter\Documents\Http\Requests\CreateDocumentRequest;
use Vaulter\Drive\Http\Controllers\Folders\CreateFolderController;
use Vaulter\Drive\Http\Requests\Folders\CreateFolderRequest;

final readonly class CreateFilesNodeController
{
    public function __construct(private CreateFolderController $folders, private CreateDocumentController $documents) {}

    public function folder(CreateFolderRequest $request): JsonResponse
    {
        return ($this->folders)($request, self::drive($request));
    }

    public function document(CreateDocumentRequest $request): JsonResponse
    {
        return ($this->documents)($request, self::drive($request));
    }

    private static function drive(FormRequest $request): string
    {
        $id = $request->input('drive_id');
        if (!is_string($id) || strtolower($id) !== $id || !Str::isUuid($id)) {
            throw ValidationException::withMessages(['drive_id' => 'A drive UUID is required.']);
        }

        return $id;
    }
}
