<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Smeta;

use DomainException;
use InvalidArgumentException;
use OverflowException;
use TypeError;

final readonly class Smeta421PrCalculator
{
    public function __construct(
        private BimRimRoundingPolicy $rounding = new BimRimRoundingPolicy(),
        private KaQuoteFreshnessPolicy $quotes = new KaQuoteFreshnessPolicy(),
    ) {}

    /**
     * Amounts in the result are bigint-compatible kopek strings. Input prices are ruble strings.
     * BIM takes per-unit base components, factors and indices. RIM takes price and norm per resource.
     */
    public function calculate(string $method, array $lines, string $estimateDate, string $rateMode = 'scale_2',
        array $limitedCostRates = []): array
    {
        if (!in_array($method, ['bim_smr', 'bim_elements', 'rim'], true) || !array_is_list($lines) || $lines === []) {
            throw new InvalidArgumentException('Expected BIM or RIM estimate lines.');
        }
        if (count($lines) > 20_000 || !array_is_list($limitedCostRates) || count($limitedCostRates) > 64) {
            throw new InvalidArgumentException('Estimate calculation exceeds its bounds.');
        }
        $total = '0.00';
        $audit = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new InvalidArgumentException('Expected an estimate line.');
            }
            $qty = $this->rounding->decimal($line['qty'] ?? null);
            $components = $method === 'rim' ? $this->rim($qty, $line['resources'] ?? [], $estimateDate) : $this->bim($qty, $line, $method === 'bim_smr');
            $this->assertMachineWages($components);
            $direct = bcadd(bcadd($components['ozp'], $components['em'], 2), $components['mat'], 2);
            $fot = bcadd($components['ozp'], $components['zpm'], 2);
            $nr = $this->percentage($fot, $this->effectiveRate($line, 'nr', $rateMode));
            $sp = $this->percentage($fot, $this->effectiveRate($line, 'sp', $rateMode));
            $lineTotal = bcadd(bcadd($direct, $nr, 2), $sp, 2);
            $total = bcadd($total, $lineTotal, 2);
            $audit[] = array_map($this->rounding->minor(...), $components + [
                'direct' => $direct, 'fot' => $fot, 'nr' => $nr, 'sp' => $sp, 'total' => $lineTotal,
            ]);
        }

        $limited = [];
        foreach ($limitedCostRates as $rate) {
            $amount = $this->percentage($total, $this->rounding->decimal($rate));
            $limited[] = $this->rounding->minor($amount);
            $total = bcadd($total, $amount, 2);
        }
        $vat = $this->percentage($total, '22');
        return [
            'method' => $method, 'vat_rate_bps' => 2200, 'nr_sp_rate_mode' => $rateMode,
            'lines_minor' => $audit, 'limited_costs_minor' => $limited,
            'total_excl_vat_minor' => $this->rounding->minor($total),
            'total_vat_minor' => $this->rounding->minor($vat),
            'total_incl_vat_minor' => $this->rounding->minor(bcadd($total, $vat, 2)),
        ];
    }

    /** Evaluate the verified regional-driver result before the archive step. */
    public function audit(string $method, array $result): array
    {
        $issues = [];
        if (($result['format'] ?? null) === 'gge' && ($result['gge_3_01_valid'] ?? null) !== true) {
            $issues[] = 'E421_GGE_SCHEMA';
        }
        if (($result['format'] ?? null) === 'xlsx' && ($result['formula_injection_scan_passed'] ?? null) !== true) {
            $issues[] = 'E421_UNSAFE_FORMULA';
        }
        if (!in_array($result['format'] ?? null, ['gge', 'xlsx'], true)) {
            $issues[] = 'E421_UNKNOWN_FORMAT';
        }

        $calculated = null;
        if ($issues === []) {
            try {
                $calculated = $this->calculate($method, $result['lines'] ?? [], $result['estimate_date'] ?? '',
                    $result['nr_sp_rate_mode'] ?? 'scale_2', $result['limited_cost_rates'] ?? []);
            } catch (DomainException $problem) {
                $issues[] = $problem->getMessage();
            } catch (InvalidArgumentException|TypeError|OverflowException) {
                $issues[] = 'E421_INVALID_CALCULATION_INPUT';
            }
            if ($calculated !== null && $calculated['total_incl_vat_minor'] !== ($result['declared_total_incl_vat_minor'] ?? null)) {
                $issues[] = 'E421_DECLARED_TOTAL_MISMATCH';
            }
        }

        return [$issues, $calculated];
    }

    private function bim(string $qty, array $line, bool $singleIndex): array
    {
        $base = $current = [];
        $smrIndex = $singleIndex ? $this->rounding->decimal($line['index_smr'] ?? null) : null;
        $this->assertMachineWages([
            'em' => $this->rounding->decimal($line['base']['em'] ?? null),
            'zpm' => $this->rounding->decimal($line['base']['zpm'] ?? null),
        ]);
        foreach (['ozp', 'em', 'zpm', 'mat'] as $component) {
            $factors = $this->factors($line['factors'][$component] ?? []);
            $price = $this->rounding->decimal($line['base'][$component] ?? null);
            $index = $smrIndex ?? $this->rounding->decimal($line['indices'][$component] ?? null);
            $base[$component] = $this->rounding->round(bcmul(bcmul($qty, $price, 14), $factors, 21), 2);
            $current[$component] = $this->rounding->round(bcmul($base[$component], $index, 9), 2);
        }
        $this->assertMachineWages($base);
        return $current;
    }

    private function rim(string $qty, array $resources, string $estimateDate): array
    {
        if (!array_is_list($resources) || $resources === [] || count($resources) > 4096) {
            throw new InvalidArgumentException('Expected a bounded RIM resource list.');
        }
        $components = array_fill_keys(['ozp', 'em', 'zpm', 'mat'], '0.00');
        foreach ($resources as $resource) {
            $component = $resource['component'] ?? null;
            if (!is_string($component) || !array_key_exists($component, $components)) {
                throw new InvalidArgumentException('Invalid estimate resource component.');
            }
            $source = $resource['source'] ?? null;
            $price = $this->rounding->decimal($resource['unit_price'] ?? null);
            $unitPrice = match ($source) {
                'fgis' => $price,
                'gosr' => $this->rounding->round(bcmul($price, $this->rounding->decimal($resource['index'] ?? null), 14), 2),
                'ka' => $this->kaPrice($resource, $estimateDate, $price),
                default => throw new InvalidArgumentException('Unknown estimate price source.'),
            };
            $norm = $this->rounding->decimal($resource['norm_per_unit'] ?? null);
            $factor = $this->factors($resource['factors'] ?? []);
            $quantity = $this->rounding->decimal($this->rounding->round(bcmul(bcmul($qty, $norm, 14), $factor, 21), 7));
            $amount = $this->rounding->round(bcmul($quantity, $unitPrice, 14), 2);
            $components[$component] = bcadd($components[$component], $amount, 2);
        }
        return $components;
    }

    private function kaPrice(array $resource, string $estimateDate, string $price): string
    {
        $special = ($resource['is_special_status_pp223'] ?? false) === true
            && ($resource['is_equipment'] ?? false) === true;
        if (!$this->quotes->isFresh($resource['quote_date'] ?? '', $estimateDate, $special)) {
            throw new DomainException('E421_KA_PRICE_EXPIRED');
        }
        return $price;
    }

    private function effectiveRate(array $line, string $key, string $mode): string
    {
        return $this->rounding->rate($line[$key.'_rate'] ?? '', $this->factorValues($line[$key.'_factors'] ?? []), $mode);
    }

    private function factors(array $factors): string
    {
        return $this->rounding->product($this->factorValues($factors));
    }

    private function factorValues(array $factors): array
    {
        if (!array_is_list($factors) || count($factors) > 16) {
            throw new InvalidArgumentException('Invalid coefficient list.');
        }
        $values = [];
        foreach ($factors as $factor) {
            $value = $this->rounding->decimal($factor['value'] ?? null);
            $basis = $factor['basis'] ?? null;
            if (!in_array($basis, ['421pr', '812pr', '774pr'], true) || bccomp($value, '0', 7) <= 0) {
                throw new DomainException('E421_INVALID_COEFFICIENT_BASIS');
            }
            $values[] = $value;
        }
        return $values;
    }

    private function assertMachineWages(array $components): void
    {
        if (bccomp($components['zpm'], $components['em'], 7) > 0) {
            throw new DomainException('E421_ZPM_EXCEEDS_EM');
        }
    }

    private function percentage(string $amount, string $rate): string
    {
        return $this->rounding->round(bcdiv(bcmul($amount, $rate, 16), '100', 18), 2);
    }
}
