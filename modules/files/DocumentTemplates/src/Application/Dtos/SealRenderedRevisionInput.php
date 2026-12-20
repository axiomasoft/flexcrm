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
        'repair_5y' => 'repair_5y',
        'oks_permanent' => 'oks_permanent',
        'personnel' => 'gph_50y',
        'gph_50y' => 'gph_50y',
        't13_standard_5y' => 't13_standard_5y',
        't13_hazardous_50y' => 't13_hazardous_50y',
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
            || !isset(self::RETENTION_BASIS_MAP[$retentionClass])) {
            throw DocumentTemplatesProblems::fromCode('invalid_seal_request', 422);
        }
    }

    public function basisCode(): string
    {
        return self::RETENTION_BASIS_MAP[$this->retentionClass];
    }
}
