<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class QueueDocxRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9._:-]{1,128}\z/'],
            'file' => $this->routeIs('files.editor-pro.docx.import')
                ? ['required', 'file', 'max:'.intdiv(DocxLimits::BYTES, 1024)]
                : ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    public function docx(): ?string
    {
        if (!$this->routeIs('files.editor-pro.docx.import')) {
            return null;
        }
        $file = $this->file('file');
        $bytes = $file instanceof UploadedFile && $file->isValid()
            ? file_get_contents($file->getPathname(), length: DocxLimits::BYTES + 1) : false;
        if ($bytes === false || strlen($bytes) > DocxLimits::BYTES) {
            throw new UnprocessableEntityHttpException('A readable DOCX file is required.');
        }

        return $bytes;
    }
}
