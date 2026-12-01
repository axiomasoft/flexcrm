<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use Illuminate\Foundation\Http\FormRequest;

final class RevokeNodeGrantRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['grant_id' => ['required', 'uuid', 'lowercase']];
    }

    /** @return array<string,mixed> */
    public function validationData(): array
    {
        return $this->query();
    }

    public function grantId(): string
    {
        return $this->validated('grant_id');
    }
}
