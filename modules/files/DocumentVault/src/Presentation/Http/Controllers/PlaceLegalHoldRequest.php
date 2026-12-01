<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PlaceLegalHoldRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'drive_id' => ['required', 'uuid', 'lowercase'],
            'target_type' => ['required', Rule::in(['drive', 'node', 'file_revision'])],
            'target_id' => ['required', 'uuid', 'lowercase'],
            'basis_code' => ['required', Rule::in(['fz402_art29', 'nk_art23', 'hr_archive', 'litigation', 'audit'])],
            'hold_until' => [
                'present', 'nullable', 'required_if:basis_code,fz402_art29,nk_art23', 'string', 'date',
                'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/D',
            ],
            'case_reference' => ['nullable', 'string', 'max:255'],
            'reporting_year' => ['nullable', 'required_if:basis_code,fz402_art29,nk_art23', 'integer', 'between:1900,9999'],
            'retention_years' => ['nullable', 'required_if:basis_code,fz402_art29,nk_art23', 'integer', 'between:1,9999'],
        ];
    }

    public function placement(): LegalHoldPlacement
    {
        $input = $this->validated();
        if ($input['target_type'] === 'drive' && $input['target_id'] !== $input['drive_id']) {
            throw ValidationException::withMessages(['target_id' => 'The target must match the drive.']);
        }

        return new LegalHoldPlacement(
            drive: $input['drive_id'],
            targetType: $input['target_type'],
            target: $input['target_id'],
            basis: $input['basis_code'],
            until: $input['hold_until'] === null ? null : new DateTimeImmutable($input['hold_until']),
            year: isset($input['reporting_year']) ? (int) $input['reporting_year'] : null,
            retentionYears: isset($input['retention_years']) ? (int) $input['retention_years'] : null,
            caseReference: $input['case_reference'] ?? null,
        );
    }
}
