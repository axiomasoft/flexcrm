<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Vaulter\EditorPro\Review\Data\CommentAnchorInput;
use Vaulter\EditorPro\Review\Enums\SelectorKind;

final class AnchoredCommentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9._:-]{1,128}\z/'],
            'body' => ['required', 'string', 'max:8192'],
            'anchor' => ['required', 'array:generation,source_position,schema_version,block_id,selector_kind,selector_payload,quote_text'],
            'anchor.generation' => ['required', 'integer', 'between:0,9007199254740991'],
            'anchor.source_position' => ['required', 'integer', 'between:0,9007199254740991'],
            'anchor.schema_version' => ['required', 'integer', 'between:1,2147483647'],
            'anchor.block_id' => ['required', 'string', 'max:255'],
            'anchor.selector_kind' => ['required', Rule::enum(SelectorKind::class)],
            'anchor.selector_payload' => ['required', 'array'],
            'anchor.quote_text' => ['nullable', 'string', 'max:4096'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    public function anchor(): CommentAnchorInput
    {
        $data = $this->validated('anchor');

        return new CommentAnchorInput(
            (int) $data['generation'], (int) $data['source_position'], (int) $data['schema_version'], $data['block_id'],
            SelectorKind::from($data['selector_kind']), $data['selector_payload'], $data['quote_text'] ?? '',
        );
    }
}
