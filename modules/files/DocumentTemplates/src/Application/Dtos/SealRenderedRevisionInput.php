<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Dtos;

use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class SealRenderedRevisionInput
{
    public const array RETENTION_BASIS_MAP = [
        'contract' => 'fz402_art29',
        'tax' => 'nk_art23',
        'repair_5y' => 'fz402_art29',
        'oks_permanent' => 'audit',
        'personnel' => 'hr_archive',
        'gph_50y' => 'hr_archive',
        't13_standard_5y' => 'hr_archive',
        't13_hazardous_50y' => 'hr_archive',
    ];

    public const array RETENTION_YEARS_MAP = [
        'contract' => 5,
        'tax' => 5,
        'repair_5y' => 5,
        'oks_permanent' => 100,
        'personnel' => 50,
        'gph_50y' => 50,
        't13_standard_5y' => 5,
        't13_hazardous_50y' => 50,
    ];

    public function __construct(
        #[FromRoute] public string $job,
        public int $renderVersion,
        public string $digest,
        public string $retentionClass,
    ) {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $job) !== 1
            || $renderVersion < 1
            || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1
            || !isset(self::RETENTION_BASIS_MAP[$retentionClass], self::RETENTION_YEARS_MAP[$retentionClass])) {
            throw DocumentTemplatesProblems::fromCode('invalid_seal_request', 422);
        }
    }

    public function basisCode(): string
    {
        return self::RETENTION_BASIS_MAP[$this->retentionClass];
    }

    public function retentionYears(): int
    {
        return self::RETENTION_YEARS_MAP[$this->retentionClass];
    }

    public function holdUntil(int $reportingYear): string
    {
        return sprintf('%04d-01-01T00:00:00Z', $reportingYear + max(5, $this->retentionYears()) + 1);
    }
}
