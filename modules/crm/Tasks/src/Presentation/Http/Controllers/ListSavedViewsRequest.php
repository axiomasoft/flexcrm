<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use FlexChassis\Wire\WireError;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

final class ListSavedViewsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'entity_handle' => ['required', 'string', 'regex:/\A(?:tsk\.task|sp\.(?!entity\z)[a-z][a-z0-9_]{0,62})\z/'],
            'shared' => ['sometimes', 'in:0,1,true,false'],
        ];
    }

    public function validationData(): array
    {
        return $this->query();
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new WireError('validation_failed', 422, 'Invalid saved views query.');
    }
}
