<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\ValueObjects;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use InvalidArgumentException;
use Stringable;

/**
 * Exact integer minor-unit monetary value for `Billing` (`ADR-N22`, `S05` §5.1 Formula 4).
 *
 * Implements commercial `roundHalfUp` (half away from zero for signed rationals) and
 * signed Hamilton largest-remainder allocation (`allocateSignedRationals`) with mathematical
 * floor toward -infinity (`floor_i <= x_i`, `rem_i in [0, 1)`) and 3-level deterministic tie-break:
 *   1. `rem_i` DESC
 *   2. `|x_i|` DESC
 *   3. `lineKey` (`strcmp` ASCII byte order) ASC
 *
 * Strictly zero floats across the entire module.
 */
final readonly class MoneyAmount implements Stringable
{
    public BigInteger $minor;

    public string $currency;

    public function __construct(
        BigInteger|int|string $minor,
        string $currency = 'RUB',
    ) {
        $normalizedCurrency = strtoupper(trim($currency));
        if (preg_match('/\A[A-Z]{3}\z/', $normalizedCurrency) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid ISO 4217 currency code "%s".', $currency));
        }

        if (is_string($minor) && preg_match('/\A-?(?:0|[1-9][0-9]*)\z/', trim($minor)) !== 1) {
            throw new InvalidArgumentException(sprintf('MoneyAmount minor units must be an exact integer string, got "%s".', $minor));
        }

        $this->minor = $minor instanceof BigInteger ? $minor : BigInteger::of(is_string($minor) ? trim($minor) : $minor);
        $this->currency = $normalizedCurrency;
    }

    public static function zero(string $currency = 'RUB'): self
    {
        return new self(BigInteger::zero(), $currency);
    }

    public static function ofMinor(BigInteger|int|string $minor, string $currency = 'RUB'): self
    {
        return new self($minor, $currency);
    }

    /**
     * Commercial `ROUND_HALF_UP` (half away from zero for signed rationals):
     * - For N >= 0: floor(N / D) + I[2 * (N mod D) >= D]
     * - For N < 0: -roundHalfUp((-N) / D)
     */
    public static function roundHalfUp(BigRational $value): BigInteger
    {
        $simplified = $value->simplified();
        $numerator = $simplified->getNumerator();
        $denominator = $simplified->getDenominator();

        if ($numerator->isZero()) {
            return BigInteger::zero();
        }

        if ($numerator->isNegative()) {
            return self::roundHalfUp(BigRational::ofFraction($numerator->negated(), $denominator))->negated();
        }

        [$quotient, $remainder] = $numerator->quotientAndRemainder($denominator);
        if ($remainder->multipliedBy(2)->compareTo($denominator) >= 0) {
            return $quotient->plus(1);
        }

        return $quotient;
    }

    /**
     * Allocates a keyed vector of signed exact rationals (`BigRational` in minor units) into
     * integer `MoneyAmount` instances via signed Hamilton largest-remainder method:
     * - Exact total `T = roundHalfUp(sum(x_i))`
     * - Mathematical floor toward -infinity (`floor_i = q_i - 1` and `rem_i = (r_i + d_i) / d_i` when `n_i < 0` and `r_i != 0`)
     * - Deficit `K = T - sum(floor_i)` in `{0 .. m}`
     * - Deterministic 3-level tie-break: `(rem_i DESC, |x_i| DESC, lineKey strcmp ASC)`
     * - Adds `+1` minor unit to the top `K` entries.
     *
     * @param array<string, BigRational> $rationalMinorByKey
     * @return array<string, self>
     */
    public static function allocateSignedRationals(array $rationalMinorByKey, string $currency = 'RUB'): array
    {
        if ($rationalMinorByKey === []) {
            return [];
        }

        $exactSum = BigRational::zero();
        $floorSum = BigInteger::zero();

        /**
         * @var list<array{
         *     key: string,
         *     x_abs: BigRational,
         *     floor: BigInteger,
         *     rem: BigRational
         * }> $entries
         */
        $entries = [];
        $seenKeys = [];

        foreach ($rationalMinorByKey as $rawKey => $rational) {
            $key = (string) $rawKey;
            if ($key === '') {
                throw new InvalidArgumentException('Hamilton allocation lineKey must be non-empty.');
            }
            if (isset($seenKeys[$key])) {
                throw new InvalidArgumentException(sprintf('Duplicate Hamilton allocation lineKey "%s".', $key));
            }
            $seenKeys[$key] = true;

            if (!$rational instanceof BigRational) {
                throw new InvalidArgumentException(sprintf('Value for lineKey "%s" must be a Brick\\Math\\BigRational.', $key));
            }

            $x = $rational->simplified();
            $exactSum = $exactSum->plus($x);

            $n = $x->getNumerator();
            $d = $x->getDenominator();
            [$q, $r] = $n->quotientAndRemainder($d);

            if ($n->isNegative() && !$r->isZero()) {
                $floor = $q->minus(1);
                $rem = BigRational::ofFraction($r->plus($d), $d)->simplified();
            } else {
                $floor = $q;
                $rem = BigRational::ofFraction($r, $d)->simplified();
            }

            $floorSum = $floorSum->plus($floor);
            $entries[] = [
                'key' => $key,
                'x_abs' => $x->abs(),
                'floor' => $floor,
                'rem' => $rem,
            ];
        }

        $totalMinor = self::roundHalfUp($exactSum);
        $deficit = $totalMinor->minus($floorSum)->toInt();

        usort(
            $entries,
            static function (array $a, array $b): int {
                $remCmp = $b['rem']->compareTo($a['rem']);
                if ($remCmp !== 0) {
                    return $remCmp;
                }

                $absCmp = $b['x_abs']->compareTo($a['x_abs']);
                if ($absCmp !== 0) {
                    return $absCmp;
                }

                return strcmp($a['key'], $b['key']);
            },
        );

        $one = BigInteger::one();
        /** @var array<string, self> $allocated */
        $allocated = [];

        foreach ($entries as $rank => $entry) {
            $minor = $rank < $deficit ? $entry['floor']->plus($one) : $entry['floor'];
            $allocated[$entry['key']] = new self($minor, $currency);
        }

        ksort($allocated, SORT_STRING);

        return $allocated;
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor->plus($other->minor), $this->currency);
    }

    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor->minus($other->minor), $this->currency);
    }

    public function negated(): self
    {
        return new self($this->minor->negated(), $this->currency);
    }

    public function isZero(): bool
    {
        return $this->minor->isZero();
    }

    public function isPositive(): bool
    {
        return $this->minor->isPositive();
    }

    public function isNegative(): bool
    {
        return $this->minor->isNegative();
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->minor->isEqualTo($other->minor);
    }

    public function toInt(): int
    {
        return $this->minor->toInt();
    }

    public function __toString(): string
    {
        return $this->minor->__toString().' '.$this->currency;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException(sprintf(
                'Currency mismatch: cannot combine %s and %s.',
                $this->currency,
                $other->currency,
            ));
        }
    }
}
