<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use FlexChassis\Kernel\Money\MoneyAmount;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use InvalidArgumentException;

final class FxSnapshotPolicy
{
    public function capture(array $deal, string $currency, int $total): array
    {
        $base = $deal['base_currency'];
        $date = $deal['fx_rate_date'];
        $source = $deal['fx_source'];
        try {
            $rate = ZeroFloatAssertion::parseExactDecimal($deal['fx_rate'], 8, 'fx_rate')->toScale(8);
            $baseMinor = BigDecimal::ofUnscaledValue($total, MoneyAmount::scaleForCurrency($currency))
                ->multipliedBy($rate)->toScale(MoneyAmount::scaleForCurrency($base), RoundingMode::HalfUp)
                ->getUnscaledValue()->toInt();
        } catch (MathException|InvalidArgumentException) {
            throw CommerceProblems::invalid();
        }
        $rateDate = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if ($total < 0 || $deal['currency'] !== $currency || !$rate->isPositive()
            || $rate->getPrecision() > 30
            || $rateDate === false || $rateDate->format('Y-m-d') !== $date
            || !in_array($source, ['cbr_rf', 'contract_fixed', 'identity'], true)
            || (($base === $currency) !== ($source === 'identity'))
            || ($source === 'identity' && !$rate->isEqualTo(1))) {
            throw CommerceProblems::invalid();
        }

        return [
            'base_currency' => $base,
            'quote_currency' => $currency,
            'fx_rate' => (string) $rate,
            'fx_source' => $source,
            'fx_rate_date' => $date,
            'base_total_minor' => $baseMinor,
            'quote_total_minor' => $total,
        ];
    }
}
