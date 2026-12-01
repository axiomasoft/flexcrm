<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use Illuminate\Foundation\Http\FormRequest;
use Vaulter\Drive\Data\ListOptions;

final class ReviewPageRequest extends FormRequest
{
    public function rules(): array
    {
        return ['limit' => ['sometimes', 'integer', 'between:1,100'], 'cursor' => ['sometimes', 'string', 'max:2048']];
    }

    public function options(): ListOptions
    {
        return new ListOptions((int) $this->validated('limit', 50), $this->validated('cursor'));
    }
}
