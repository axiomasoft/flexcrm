<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use LogicException;
use stdClass;

final readonly class LegalHoldPolicyDto
{
    private function __construct(
        public bool $required,
        public ?string $basisCode,
        public ?int $reportingYear,
        public ?int $retentionYears,
        public ?DateTimeImmutable $holdUntil,
    ) {}

    public static function fromObject(stdClass $input): self
    {
        $required = $input->required ?? $input->enabled ?? null;
        if (!is_bool($required) || (isset($input->required, $input->enabled) && $input->required !== $input->enabled)) {
            throw DocumentTemplatesProblems::fromCode('invalid_legal_hold_policy');
        }
        $basis = $input->basis_code ?? null;
        $year = $input->reporting_year ?? null;
        $years = $input->retention_years ?? null;
        $until = $input->hold_until ?? null;
        if (!$required && $basis === null && $year === null && $years === null && $until === null) {
            return new self(false, null, null, null, null);
        }
        $minimum = match ($basis) {
            'fz402_art29', 'nk_art23', 'repair_5y', 't13_standard_5y', 'hr_archive', 'litigation', 'audit', 'oks_permanent' => 5,
            'gph_50y', 't13_hazardous_50y' => 50,
            default => null,
        };
        if ($minimum === null || !is_int($year) || $year < 1990 || $year > 2200
            || !is_int($years) || $years < $minimum || $years > 32767 || $year + $years > 9998
            || ($basis !== 'oks_permanent' && !is_string($until))
            || ($until !== null && (!is_string($until)
                || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z/', $until) !== 1))) {
            throw DocumentTemplatesProblems::fromCode('invalid_legal_hold_policy');
        }
        if ($basis === 'oks_permanent') {
            if ($until !== null) {
                throw DocumentTemplatesProblems::fromCode('invalid_legal_hold_policy');
            }

            return new self($required, $basis, $year, $years, null);
        }
        $date = DateTimeImmutable::createFromFormat(DATE_ATOM, $until);
        if ($date === false || DateTimeImmutable::getLastErrors() !== false || $date <= new DateTimeImmutable()
            || $date < new DateTimeImmutable(sprintf('%04d-01-01T00:00:00Z', $year + $years + 1))) {
            throw DocumentTemplatesProblems::fromCode('invalid_legal_hold_policy');
        }

        return new self($required, $basis, $year, $years, $date);
    }

    /** @return array{required:bool,basis_code:?string,reporting_year:?int,retention_years:?int,hold_until:?string} */
    public function fields(): array
    {
        return [
            'required' => $this->required, 'basis_code' => $this->basisCode, 'reporting_year' => $this->reportingYear,
            'retention_years' => $this->retentionYears, 'hold_until' => $this->holdUntil?->format(DATE_ATOM),
        ];
    }

    public function vaultBasis(): string
    {
        return match ($this->basisCode) {
            'repair_5y' => 'fz402_art29',
            'oks_permanent' => 'audit',
            't13_standard_5y', 't13_hazardous_50y', 'gph_50y' => 'hr_archive',
            default => $this->basisCode ?? throw new LogicException('A legal hold requires a basis code.'),
        };
    }
}
