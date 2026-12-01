<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use Illuminate\Foundation\Http\FormRequest;

final class CommentStateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'between:0,2147483647'],
            'value' => ['required', 'boolean'],
        ];
    }
}
