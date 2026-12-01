<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use Illuminate\Foundation\Http\FormRequest;

final class DecideSuggestionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'generation' => ['required', 'integer', 'between:0,9007199254740991'],
            'version' => ['required', 'integer', 'between:1,2147483647'],
            'command_id' => ['required', 'uuid', 'lowercase'],
        ];
    }
}
