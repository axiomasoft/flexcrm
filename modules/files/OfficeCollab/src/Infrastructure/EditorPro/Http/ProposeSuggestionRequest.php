<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ProposeSuggestionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'id' => ['required', 'uuid', 'lowercase'],
            'group_id' => ['sometimes', 'uuid', 'lowercase'],
            'generation' => ['required', 'integer', 'between:0,9007199254740991'],
            'base_position' => ['required', 'integer', 'between:0,9007199254740991'],
            'schema_version' => ['required', 'integer', 'between:1,2147483647'],
            'kind' => ['required', Rule::in(['text', 'mark_change', 'attr_change', 'block_split', 'block_join', 'list_change', 'table_change'])],
            'block_id' => ['required', 'string', 'max:255'],
            'from_utf16' => ['required_if:kind,text', 'integer', 'between:0,9007199254740991'],
            'to_utf16' => ['required_if:kind,text', 'integer', 'between:0,9007199254740991'],
            'before' => ['nullable', 'string', 'max:16384'],
            'after' => ['nullable', 'string', 'max:16384'],
            'selector' => ['sometimes', 'array', 'max:32'],
            'payload' => ['sometimes', 'array', 'max:32'],
        ];
    }
}
