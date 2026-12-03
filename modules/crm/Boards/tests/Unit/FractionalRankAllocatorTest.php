<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Tests\Unit;

use FlexCrm\Modules\Boards\Domain\Services\FractionalRankAllocator;
use PHPUnit\Framework\TestCase;

final class FractionalRankAllocatorTest extends TestCase
{
    public function test_base62_monotonic_order_and_2byte_jitter(): void
    {
        $allocator = new FractionalRankAllocator();

        // Verify strict ASCII COLLATE "C" ordering of the 62-char Base-62 alphabet
        self::assertSame(62, strlen(FractionalRankAllocator::ALPHABET));
        for ($i = 1; $i < 62; ++$i) {
            self::assertLessThan(
                0,
                strcmp(FractionalRankAllocator::ALPHABET[$i - 1], FractionalRankAllocator::ALPHABET[$i]),
                'Base-62 alphabet must be strictly monotonic under ASCII strcmp / COLLATE "C".',
            );
        }

        // Initial rank + 2-byte jitter
        $initial = $allocator->allocate(null, null);
        self::assertSame(3, strlen($initial));
        self::assertMatchesRegularExpression('/\A[0-9A-Za-z]{3}\z/', $initial);

        // Concurrent insertions between identical bounds vary via 2-byte jitter while staying strictly inside (prev, next)
        $distinctJitters = [];
        for ($k = 0; $k < 25; ++$k) {
            $cand = $allocator->allocate('0U', '0V');
            self::assertLessThan(0, strcmp('0U', $cand));
            self::assertLessThan(0, strcmp($cand, '0V'));
            $distinctJitters[$cand] = true;
        }
        self::assertGreaterThan(1, count($distinctJitters), '2-byte Base-62 jitter must disperse concurrent drops.');

        // 80 sequential prepends before head
        $head = $initial;
        for ($i = 0; $i < 80; ++$i) {
            $nextHead = $allocator->allocate(null, $head);
            self::assertLessThan(0, strcmp($nextHead, $head), sprintf('Prepend #%d failed: %s >= %s', $i, $nextHead, $head));
            $head = $nextHead;
        }

        // 80 sequential appends after tail
        $tail = $initial;
        for ($i = 0; $i < 80; ++$i) {
            $nextTail = $allocator->allocate($tail, null);
            self::assertLessThan(0, strcmp($tail, $nextTail), sprintf('Append #%d failed: %s >= %s', $i, $tail, $nextTail));
            $tail = $nextTail;
        }

        // Adversarial bisections into the tightest adjacent interval -> eventually exceeds 64 bytes and triggers rebalance
        $left = '0U';
        $right = '0V';
        $triggeredRebalance = false;
        for ($i = 0; $i < 600; ++$i) {
            $mid = $allocator->allocate($left, $right);
            self::assertLessThan(0, strcmp($left, $mid), sprintf('Midpoint #%d failed left bound: %s >= %s', $i, $left, $mid));
            self::assertLessThan(0, strcmp($mid, $right), sprintf('Midpoint #%d failed right bound: %s >= %s', $i, $mid, $right));
            if ($allocator->needsRebalance($mid)) {
                $triggeredRebalance = true;
                break;
            }
            // Alternate left/right narrowing to stress both Subcase A (strict prefix) and Subcase B (adjacent digits)
            if ($i % 2 === 0) {
                $right = $mid;
            } else {
                $left = $mid;
            }
        }
        self::assertTrue($triggeredRebalance, 'Repeated bisections must cross the 64-byte rebalance threshold.');

        // Window rebalance W <= 512 compresses all 512 keys back down to <= 5 bytes in strict monotonic order
        $rebalanced = $allocator->rebalanceKeys(512);
        self::assertCount(512, $rebalanced);
        for ($i = 0; $i < 512; ++$i) {
            self::assertLessThanOrEqual(5, strlen($rebalanced[$i]));
            if ($i > 0) {
                self::assertLessThan(0, strcmp($rebalanced[$i - 1], $rebalanced[$i]));
            }
        }
    }
}
