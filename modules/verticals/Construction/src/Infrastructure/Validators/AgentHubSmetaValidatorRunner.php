<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Validators;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Construction\Domain\Contracts\SmetaValidatorRunner;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateMethodology;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateValidationReport;
use Illuminate\Database\ConnectionInterface;

/**
 * Invokes isolated Rust `AgentHub::SmetaValidator` inside `bwrap` (`Tx0` only, strictly zero DB tx `S04`).
 */
final readonly class AgentHubSmetaValidatorRunner implements SmetaValidatorRunner
{
    /**
     * @param ?Closure(string, ?string): string $vaulterFileReader Reads estimate bytes by `(accountId, sourceFileId)`
     * @param ?Closure(array<string, mixed>): array<string, mixed> $bwrapExecutor Invokes `AgentHub::SmetaValidator` in `bwrap`
     */
    public function __construct(
        private ?ConnectionInterface $db = null,
        private ?Closure $vaulterFileReader = null,
        private ?Closure $bwrapExecutor = null,
    ) {}

    public function validate421Pr(
        string $accountId,
        string $companyId,
        string $estimateId,
        ?string $sourceFileId,
        EstimateMethodology $methodology,
        string $priceLevelQuarter,
        array $options = [],
    ): EstimateValidationReport {
        if ($this->db !== null) {
            ExternalIoGuard::assertOutsideTransaction($this->db, 'agent_hub.smeta_validator_bwrap');
        }

        $sourceBytes = null;
        if ($sourceFileId !== null && $this->vaulterFileReader !== null) {
            $sourceBytes = ($this->vaulterFileReader)($accountId, $sourceFileId);
        }

        if ($this->bwrapExecutor === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'construction.smeta_validator_unavailable',
                detail: 'AgentHub::SmetaValidator bwrap executor is not configured in this environment.',
                retryable: true,
            );
        }

        $rawResult = ($this->bwrapExecutor)([
            'sandbox' => 'bwrap',
            'binary' => 'agent_hub_smeta_validator',
            'account_id' => $accountId,
            'company_id' => $companyId,
            'estimate_id' => $estimateId,
            'source_file_id' => $sourceFileId,
            'source_payload_sha256' => $sourceBytes !== null ? hash('sha256', $sourceBytes) : null,
            'methodology' => $methodology->value,
            'price_level_quarter' => $priceLevelQuarter,
            'options' => $options,
        ]);

        /** @var list<string> $warnings */
        $warnings = array_values(array_map('strval', is_array($rawResult['warnings'] ?? null) ? $rawResult['warnings'] : []));
        /** @var list<string> $errors */
        $errors = array_values(array_map('strval', is_array($rawResult['errors'] ?? null) ? $rawResult['errors'] : []));
        /** @var list<array{section_code: string, line_no: int, normative_code: string, item_kind: string, name: string, okei_unit_code: string, unit_label: string, quantity: string, unit_price_net_minor: int, overhead_bps: int, profit_bps: int, line_net_minor: int, internal_unit_cost_minor: int}> $items */
        $items = is_array($rawResult['normalized_items'] ?? null) ? array_values($rawResult['normalized_items']) : [];
        /** @var array<string, mixed> $meta */
        $meta = is_array($rawResult['metadata'] ?? null) ? $rawResult['metadata'] : [];

        return new EstimateValidationReport(
            validation421PrStatus: (string) ($rawResult['validation_421pr_status'] ?? 'failed'),
            methodology: $methodology,
            priceLevelQuarter: $priceLevelQuarter,
            totalDirectCostMinor: (int) ($rawResult['total_direct_cost_minor'] ?? 0),
            totalOverheadMinor: (int) ($rawResult['total_overhead_minor'] ?? 0),
            totalEstimatedProfitMinor: (int) ($rawResult['total_estimated_profit_minor'] ?? 0),
            totalNetMinor: (int) ($rawResult['total_net_minor'] ?? 0),
            vatRateCode: VatRateCode::from((string) ($rawResult['vat_rate_code'] ?? VatRateCode::Vat22->value)),
            totalVatMinor: (int) ($rawResult['total_vat_minor'] ?? 0),
            totalGrossMinor: (int) ($rawResult['total_gross_minor'] ?? 0),
            warnings: $warnings,
            errors: $errors,
            normalizedItems: $items,
            metadata: $meta,
        );
    }
}
