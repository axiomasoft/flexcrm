<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Services;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * LexoRank Base-62 (`COLLATE "C"`) rank allocator with 2-byte random jitter and
 * local window (`W <= 512`) rebalance support (`CF-17`, `domains/03` §6.2).
 *
 * Strictly uses the 62-character ASCII alphabet `0-9A-Za-z` (`'0' < '9' < 'A' < 'Z' < 'a' < 'z'`).
 * Appends a 2-byte jitter where the final character is always in `1-9A-Za-z` (`!== '0'`),
 * mathematically guaranteeing non-empty midpoint space between any two distinct keys.
 */
final readonly class FractionalRankAllocator
{
    public const string ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public const int BASE = 62;

    public const int REBALANCE_LENGTH_THRESHOLD = 64;

    public const int MAX_REBALANCE_WINDOW = 512;

    private const string RANK_PATTERN = '/\A[0-9A-Za-z]{1,128}\z/';

    /**
     * @param (Closure(int, int): int)|null $randomInt `fn(int $min, int $max): int`
     */
    public function __construct(
        private ?Closure $randomInt = null,
    ) {}

    #[\NoDiscard]
    public function allocate(?string $prevRank, ?string $nextRank, bool $withJitter = true): string
    {
        if ($prevRank !== null) {
            $this->assertValidRank($prevRank, 'prevRank');
        }
        if ($nextRank !== null) {
            $this->assertValidRank($nextRank, 'nextRank');
            if (ltrim($nextRank, '0') === '') {
                throw new DomainProblem(
                    ProblemCategory::Conflict,
                    'boards.rank_space_exhausted',
                    'Cannot allocate a Base-62 rank strictly before an all-zero rank key.',
                );
            }
        }

        if ($prevRank !== null && $nextRank !== null && strcmp($prevRank, $nextRank) >= 0) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_rank_bounds',
                sprintf('prevRank "%s" must be strictly less than nextRank "%s" under COLLATE "C".', $prevRank, $nextRank),
            );
        }

        $midPrefix = $this->computeMidpointPrefix($prevRank, $nextRank);
        if (! $withJitter) {
            return $this->ensureNonZeroTail($midPrefix);
        }

        return $midPrefix.$this->generateTwoByteJitter();
    }

    #[\NoDiscard]
    public function needsRebalance(string $rankKey): bool
    {
        return strlen($rankKey) > self::REBALANCE_LENGTH_THRESHOLD;
    }

    /**
     * Generates `$count` (`1 <= $count <= 512`) evenly spaced compact Base-62 keys (`<= 5` bytes when unbounded
     * or well-separated) strictly between optional `$lowerExclusive` and `$upperExclusive`.
     *
     * @return list<string>
     */
    #[\NoDiscard]
    public function rebalanceKeys(
        int $count,
        ?string $lowerExclusive = null,
        ?string $upperExclusive = null,
    ): array {
        if ($count < 1 || $count > self::MAX_REBALANCE_WINDOW) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_rebalance_window',
                sprintf('Rebalance window count must be between 1 and %d, got %d.', self::MAX_REBALANCE_WINDOW, $count),
            );
        }

        if ($lowerExclusive !== null) {
            $this->assertValidRank($lowerExclusive, 'lowerExclusive');
        }
        if ($upperExclusive !== null) {
            $this->assertValidRank($upperExclusive, 'upperExclusive');
        }
        if ($lowerExclusive !== null && $upperExclusive !== null && strcmp($lowerExclusive, $upperExclusive) >= 0) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_rank_bounds',
                sprintf('lowerExclusive "%s" must be strictly less than upperExclusive "%s".', $lowerExclusive, $upperExclusive),
            );
        }

        // Try compact fixed-width Base-62 spaces (W = 3, 4, 5 bytes => <= 5 bytes!) before recursive subdivision
        foreach ([3, 4, 5] as $width) {
            $compact = $this->tryFixedWidthInterpolation($count, $width, $lowerExclusive, $upperExclusive);
            if ($compact !== null) {
                return $compact;
            }
        }

        return $this->subdivideRange($count, $lowerExclusive, $upperExclusive);
    }

    /**
     * @return list<string>|null
     */
    private function tryFixedWidthInterpolation(
        int $count,
        int $width,
        ?string $lowerExclusive,
        ?string $upperExclusive,
    ): ?array {
        $space = 1;
        for ($i = 0; $i < $width; ++$i) {
            $space *= self::BASE;
        }

        $minInt = 1;
        if ($lowerExclusive !== null) {
            $minInt = $this->decodeFixedWidthPrefix($lowerExclusive, $width);
            while ($minInt < $space && strcmp($this->encodeFixedWidth($minInt, $width), $lowerExclusive) <= 0) {
                ++$minInt;
            }
        }

        $maxInt = $space - 1;
        if ($upperExclusive !== null) {
            $maxInt = $this->decodeFixedWidthPrefix($upperExclusive, $width);
            while ($maxInt >= 0 && strcmp($this->encodeFixedWidth($maxInt, $width), $upperExclusive) >= 0) {
                --$maxInt;
            }
        }

        $available = $maxInt - $minInt + 1;
        if ($available < ($count + 1) * 2) {
            return null;
        }

        $step = intdiv($available, $count + 1);
        if ($step < 2) {
            return null;
        }

        $keys = [];
        $prevKey = $lowerExclusive;
        for ($i = 1; $i <= $count; ++$i) {
            $val = $minInt + ($step * $i);
            if ($val % self::BASE === 0) {
                $val = ($val + 1 <= $maxInt) ? ($val + 1) : ($val - 1);
            }
            if ($val < $minInt || $val > $maxInt) {
                return null;
            }
            $candidate = $this->encodeFixedWidth($val, $width);
            if (($prevKey !== null && strcmp($candidate, $prevKey) <= 0)
                || ($upperExclusive !== null && strcmp($candidate, $upperExclusive) >= 0)) {
                return null;
            }
            $keys[] = $candidate;
            $prevKey = $candidate;
        }

        return $keys;
    }

    private function decodeFixedWidthPrefix(string $key, int $width): int
    {
        $val = 0;
        $len = strlen($key);
        for ($i = 0; $i < $width; ++$i) {
            $digit = $i < $len ? $this->charIndex($key[$i]) : 0;
            $val = ($val * self::BASE) + $digit;
        }

        return $val;
    }

    /**
     * @return list<string>
     */
    private function subdivideRange(int $count, ?string $lower, ?string $upper): array
    {
        if ($count === 1) {
            return [$this->allocate($lower, $upper, false)];
        }

        $midIdx = intdiv($count, 2);
        $midKey = $this->allocate($lower, $upper, false);

        $left = $midIdx > 0 ? $this->subdivideRange($midIdx, $lower, $midKey) : [];
        $rightCount = $count - $midIdx - 1;
        $right = $rightCount > 0 ? $this->subdivideRange($rightCount, $midKey, $upper) : [];

        return [...$left, $midKey, ...$right];
    }

    private function computeMidpointPrefix(?string $prevRank, ?string $nextRank): string
    {
        if ($prevRank === null && $nextRank === null) {
            return 'U';
        }

        if ($prevRank === null && $nextRank !== null) {
            return $this->midpointBeforeNonZero($nextRank);
        }

        if ($prevRank !== null && $nextRank === null) {
            return $this->midpointAfter($prevRank);
        }

        /** @var string $prev */
        $prev = $prevRank;
        /** @var string $next */
        $next = $nextRank;

        $prevLen = strlen($prev);
        $nextLen = strlen($next);
        $minLen = min($prevLen, $nextLen);
        $lcp = 0;

        while ($lcp < $minLen && $prev[$lcp] === $next[$lcp]) {
            ++$lcp;
        }

        // Subcase A: $prev is a strict prefix of $next (e.g. "0U" and "0U05")
        if ($lcp === $prevLen) {
            $tail = substr($next, $lcp);
            if (ltrim($tail, '0') === '') {
                throw new DomainProblem(
                    ProblemCategory::Conflict,
                    'boards.rank_space_exhausted',
                    'Adjacent zero-suffixed rank keys require column window rebalance.',
                );
            }

            return $prev.$this->midpointBeforeNonZero($tail);
        }

        // Subcase B: $prev and $next diverge at $lcp ($prev[$lcp] < $next[$lcp])
        $pIdx = $this->charIndex($prev[$lcp]);
        $nIdx = $this->charIndex($next[$lcp]);

        if ($nIdx - $pIdx > 1) {
            $midIdx = $pIdx + intdiv($nIdx - $pIdx, 2);

            return substr($prev, 0, $lcp).self::ALPHABET[$midIdx];
        }

        // Adjacent digits at $lcp ($nIdx === $pIdx + 1): any extension of substr($prev, 0, $lcp + 1)
        // is strictly < $next, so advance strictly past the suffix of $prev!
        $prevPrefix = substr($prev, 0, $lcp + 1);
        $prevSuffix = substr($prev, $lcp + 1);

        return $prevPrefix.$this->midpointAfter($prevSuffix);
    }

    private function midpointBeforeNonZero(string $upper): string
    {
        $len = strlen($upper);
        for ($i = 0; $i < $len; ++$i) {
            $idx = $this->charIndex($upper[$i]);
            if ($idx === 0) {
                continue;
            }
            $zeros = substr($upper, 0, $i);
            if ($idx > 1) {
                return $zeros.self::ALPHABET[intdiv($idx, 2)];
            }

            // $idx === 1 (e.g. "1..." or "001..."): "0...00U" < "0...01..." and non-zero!
            return $zeros.'0U';
        }

        throw new DomainProblem(
            ProblemCategory::Conflict,
            'boards.rank_space_exhausted',
            'Cannot allocate before an all-zero rank key.',
        );
    }

    private function midpointAfter(string $lower): string
    {
        if ($lower === '') {
            return 'U';
        }

        $len = strlen($lower);
        for ($i = 0; $i < $len; ++$i) {
            $idx = $this->charIndex($lower[$i]);
            if ($idx < 60) {
                $midIdx = $idx + max(1, intdiv(61 - $idx, 2));

                return substr($lower, 0, $i).self::ALPHABET[$midIdx];
            }
        }

        return $lower.'U';
    }

    private function generateTwoByteJitter(): string
    {
        $rand = $this->randomInt ?? static fn (int $min, int $max): int => random_int($min, $max);
        $first = $rand(0, 61);
        // Never emit '0' as the trailing byte so strict-prefix intervals always remain subdividable
        $second = $rand(1, 61);

        return self::ALPHABET[$first].self::ALPHABET[$second];
    }

    private function ensureNonZeroTail(string $key): string
    {
        if ($key !== '' && $key[strlen($key) - 1] !== '0') {
            return $key;
        }

        return $key.'U';
    }

    private function encodeFixedWidth(int $value, int $width): string
    {
        $chars = array_fill(0, $width, '0');
        $rem = $value;
        for ($i = $width - 1; $i >= 0; --$i) {
            $chars[$i] = self::ALPHABET[$rem % self::BASE];
            $rem = intdiv($rem, self::BASE);
        }

        return implode('', $chars);
    }

    private function charIndex(string $ch): int
    {
        $pos = strpos(self::ALPHABET, $ch);
        if ($pos === false) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_rank_key',
                sprintf('Invalid Base-62 character "%s".', $ch),
            );
        }

        return $pos;
    }

    private function assertValidRank(string $rank, string $field): void
    {
        if (preg_match(self::RANK_PATTERN, $rank) !== 1) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_rank_key',
                sprintf('%s "%s" must match 1..128 Base-62 ASCII characters.', $field, $rank),
            );
        }
    }
}
