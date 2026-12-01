<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use Illuminate\Foundation\Http\FormRequest;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Enums\NodeKind;

final class ListFilesNodesRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'drive_id' => ['required', 'uuid', 'lowercase'],
            'parent_id' => ['sometimes', 'uuid', 'lowercase'],
            'limit' => ['sometimes', 'integer', 'between:1,200'],
            'after' => ['sometimes', 'string', 'max:2048'],
        ];
    }

    /** @return array<string,mixed> */
    public function validationData(): array
    {
        return $this->query();
    }

    public function options(NodeKind $kind): ListOptions
    {
        return new ListOptions(
            perPage: (int) $this->validated('limit', 50),
            cursor: $this->validated('after'),
            kinds: [$kind],
        );
    }
}
