<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Contracts;

use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateMethodology;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateValidationReport;

/**
 * Isolated `bwrap` runner invoking Rust `AgentHub::SmetaValidator` strictly outside DB transactions (`S04`).
 */
interface SmetaValidatorRunner
{
    /**
     * @param array<string, mixed> $options
     */
    #[\NoDiscard]
    public function validate421Pr(
        string $accountId,
        string $companyId,
        string $estimateId,
        ?string $sourceFileId,
        EstimateMethodology $methodology,
        string $priceLevelQuarter,
        array $options = [],
    ): EstimateValidationReport;
}
