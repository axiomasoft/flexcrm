<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use InvalidArgumentException;

final readonly class AuditMerkleTree
{
    /** @var list<list<string>> */
    private array $levels;

    /** @param non-empty-list<string> $leaves Binary SHA-256 digests in transaction cursor order. */
    public function __construct(array $leaves)
    {
        if ($leaves === [] || count(array_filter($leaves, static fn (string $leaf) => strlen($leaf) !== 32)) !== 0) {
            throw new InvalidArgumentException('A Merkle tree requires SHA-256 leaves.');
        }

        $levels = [$leaves];
        while (count($leaves) > 1) {
            $next = [];
            for ($i = 0, $count = count($leaves); $i < $count; $i += 2) {
                $next[] = isset($leaves[$i + 1]) ? self::node($leaves[$i], $leaves[$i + 1]) : $leaves[$i];
            }
            $levels[] = $leaves = $next;
        }
        $this->levels = $levels;
    }

    public function root(): string
    {
        return $this->levels[count($this->levels) - 1][0];
    }

    /** @return list<string> Binary siblings, from leaf to root. */
    public function path(int $index): array
    {
        if (!isset($this->levels[0][$index])) {
            throw new InvalidArgumentException('Leaf index is outside the Merkle tree.');
        }

        $path = [];
        foreach ($this->levels as $level) {
            if (isset($level[$index ^ 1])) {
                $path[] = $level[$index ^ 1];
            }
            $index = intdiv($index, 2);
        }

        return $path;
    }

    /** @param list<string> $path */
    public static function verify(string $leaf, int $index, int $count, array $path, string $root): bool
    {
        if ($index < 0 || $index >= $count || strlen($leaf) !== 32 || strlen($root) !== 32) {
            return false;
        }
        $used = 0;
        while ($count > 1) {
            if (($index ^ 1) < $count) {
                $sibling = $path[$used++] ?? '';
                if (strlen($sibling) !== 32) {
                    return false;
                }
                $leaf = $index % 2 === 0 ? self::node($leaf, $sibling) : self::node($sibling, $leaf);
            }
            $index = intdiv($index, 2);
            $count = intdiv($count + 1, 2);
        }

        return $used === count($path) && hash_equals($root, $leaf);
    }

    private static function node(string $left, string $right): string
    {
        return hash('sha256', "\x01".$left.$right, true);
    }
}
