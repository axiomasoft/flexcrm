<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Controllers;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

final class UnsubscribeRequest extends FormRequest
{
    public function rules(): array
    {
        return ['List-Unsubscribe' => ['bail', 'required', 'string', 'in:One-Click']];
    }

    public function validationData(): array
    {
        $type = strtolower(trim(explode(';', $this->headers->get('Content-Type', ''), 2)[0]));
        if (!in_array($type, ['application/x-www-form-urlencoded', 'multipart/form-data'], true)) {
            throw SalesProblems::fromCode('invalid_content_type', 415, 'One-click unsubscribe requires form data.');
        }

        return $this->request->all();
    }

    protected function failedValidation(Validator $validator): never
    {
        throw SalesProblems::invalidInput();
    }
}
