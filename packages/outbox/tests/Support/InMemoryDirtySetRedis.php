<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Support;

use FlexChassis\Outbox\DirtySet\DirtySetRedisInterface;

/**
 * Deterministic in-memory Redis 7 ZSET + Lua simulator (including claim_next_v3 rotating cursor
 * and lazy quarantine pruning) for offline unit tests.
 */
final class InMemoryDirtySetRedis implements DirtySetRedisInterface
{
    /** @var array<string, array<string, int>> */
    public array $zsets = [];

    /** @var array<string, array<string, int|string>> */
    public array $hashes = [];

    /** @var array<string, string> */
    public array $strings = [];

    public bool $failOnZAddNx = false;

    public bool $failOnQuarantine = false;

    public bool $failOnSettle = false;

    public int $lastBudgetMs = 0;

    public int $lastClaimVisitedCount = 0;

    public function zAddNx(string $key, int $score, string $member, int $budgetMs = 50): bool
    {
        $this->lastBudgetMs = $budgetMs;
        if ($this->failOnZAddNx) {
            throw new \RuntimeException('Simulated Redis outage on ZADD NX.');
        }

        if (! isset($this->zsets[$key])) {
            $this->zsets[$key] = [];
        }

        if (array_key_exists($member, $this->zsets[$key])) {
            return false;
        }

        $this->zsets[$key][$member] = $score;

        return true;
    }

    public function zAdd(string $key, int $score, string $member): bool
    {
        $existed = isset($this->zsets[$key][$member]);
        $this->zsets[$key][$member] = $score;

        return ! $existed;
    }

    public function zRem(string $key, string $member): int
    {
        if (! isset($this->zsets[$key][$member])) {
            return 0;
        }
        unset($this->zsets[$key][$member]);

        return 1;
    }

    public function zScore(string $key, string $member): ?int
    {
        return $this->zsets[$key][$member] ?? null;
    }

    public function zCard(string $key): int
    {
        return count($this->zsets[$key] ?? []);
    }

    /**
     * @return array<string, int>
     */
    public function zRangeWithScores(string $key, int $start, int $stop): array
    {
        $set = $this->zsets[$key] ?? [];
        asort($set, SORT_NUMERIC);
        $keys = array_keys($set);
        $len = count($keys);
        if ($len === 0) {
            return [];
        }

        $s = $start < 0 ? max(0, $len + $start) : $start;
        $e = $stop < 0 ? $len + $stop : min($len - 1, $stop);
        if ($s > $e || $s >= $len) {
            return [];
        }

        $out = [];
        for ($i = $s; $i <= $e; $i++) {
            $m = $keys[$i];
            $out[$m] = $set[$m];
        }

        return $out;
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string|int>  $args
     */
    public function evalLua(string $script, array $keys, array $args): mixed
    {
        if (str_contains($script, 'claim_next_v3') || str_contains($script, 'claim_next_v2') || str_contains($script, 'ZMPOP')) {
            $dirtyKey = $keys[0];
            $inflightKey = $keys[1];
            $quarantineKey = $keys[2];
            $ownersKey = $keys[3];
            $cursorKey = $keys[4] ?? null;

            $nowMs = (int) $args[0];
            $inflightTtlMs = (int) $args[1];
            $maxPromote = (int) $args[2];

            // 1. Reclaim expired inflight
            $inflight = $this->zsets[$inflightKey] ?? [];
            asort($inflight, SORT_NUMERIC);
            $promoted = 0;
            foreach ($inflight as $member => $exp) {
                if ($exp > $nowMs || $promoted >= $maxPromote) {
                    break;
                }
                unset($this->zsets[$inflightKey][$member], $this->hashes[$ownersKey][$member]);
                $qScore = $this->zsets[$quarantineKey][$member] ?? null;
                if ($qScore === null || $qScore <= $nowMs) {
                    unset($this->zsets[$quarantineKey][$member]);
                    $this->zAddNx($dirtyKey, $nowMs, (string) $member);
                }
                $promoted++;
            }

            // 2. Release expired quarantine
            $quar = $this->zsets[$quarantineKey] ?? [];
            asort($quar, SORT_NUMERIC);
            $released = 0;
            foreach ($quar as $member => $relAt) {
                if ($relAt > $nowMs || $released >= $maxPromote) {
                    break;
                }
                unset($this->zsets[$quarantineKey][$member]);
                $this->zAddNx($dirtyKey, $nowMs, (string) $member);
                $released++;
            }

            // 3. Fair rotating-cursor scan + lazy quarantine pruning
            $total = $this->zCard($dirtyKey);
            if ($total === 0) {
                if ($cursorKey !== null) {
                    unset($this->strings[$cursorKey]);
                }

                return false;
            }

            $startOffset = $cursorKey !== null ? (int) ($this->strings[$cursorKey] ?? 0) : 0;
            if ($startOffset < 0 || $startOffset >= $total) {
                $startOffset = 0;
            }

            $claim = false;
            $pageSize = 64;
            $maxScan = 512;
            $scanned = 0;
            $offset = $startOffset;
            $wrapped = false;
            $wrapEnd = $startOffset;

            while ($scanned < $maxScan && $claim === false) {
                $count = $pageSize;
                if ($wrapped) {
                    $left = $wrapEnd - $offset;
                    if ($left <= 0) {
                        break;
                    }
                    if ($left < $count) {
                        $count = $left;
                    }
                }

                $page = $this->zRangeWithScores($dirtyKey, $offset, $offset + $count - 1);
                if ($page === []) {
                    if (! $wrapped && $startOffset > 0) {
                        $wrapped = true;
                        $offset = 0;
                    } else {
                        $offset = 0;
                        break;
                    }
                } else {
                    $visited = 0;
                    $removedFromDirty = 0;
                    foreach ($page as $member => $dirtyScore) {
                        $member = (string) $member;
                        $visited++;
                        $scanned++;

                        $qScore = $this->zScore($quarantineKey, $member);
                        if ($qScore !== null && $qScore > $nowMs) {
                            $this->zRem($dirtyKey, $member);
                            $removedFromDirty++;
                        } else {
                            $lScore = $this->zScore($inflightKey, $member);
                            if (! ($lScore !== null && $lScore > $nowMs)) {
                                $expiresAt = $nowMs + $inflightTtlMs;
                                $this->zRem($dirtyKey, $member);
                                $this->zRem($quarantineKey, $member);
                                $this->zAdd($inflightKey, $expiresAt, $member);
                                $this->hashes[$ownersKey][$member] = (string) $args[3];
                                $removedFromDirty++;
                                $claim = [$member, (string) $dirtyScore, (string) $expiresAt];
                                break;
                            }
                        }
                    }

                    $offset = $offset + $visited - $removedFromDirty;
                    if ($wrapped) {
                        $wrapEnd -= $removedFromDirty;
                    }

                    if ($claim === false) {
                        if ($visited < $count) {
                            if (! $wrapped && $startOffset > 0) {
                                $wrapped = true;
                                $offset = 0;
                            } else {
                                if (! $wrapped) {
                                    $offset = 0;
                                }
                                break;
                            }
                        } elseif ($wrapped && $offset >= $wrapEnd) {
                            break;
                        }
                    }
                }
            }

            $this->lastClaimVisitedCount = $scanned;

            if ($cursorKey !== null) {
                $remaining = $this->zCard($dirtyKey);
                if ($remaining === 0 || $offset === 0 || $offset >= $remaining) {
                    unset($this->strings[$cursorKey]);
                } else {
                    $this->strings[$cursorKey] = (string) $offset;
                }
            }

            return $claim;
        }

        if (str_contains($script, 'HINCRBY')) {
            if ($this->failOnQuarantine) {
                throw new \RuntimeException('Simulated Redis outage during quarantine.');
            }
            [$dirtyKey, $inflightKey, $ownersKey, $quarantineKey, $failuresKey] = $keys;
            [$member, $nowMs, $token] = $args;
            $member = (string) $member;
            $nowMs = (int) $nowMs;
            $lease = $this->zScore($inflightKey, $member);
            if ($lease === null || $lease <= $nowMs || ($this->hashes[$ownersKey][$member] ?? null) !== $token) {
                return false;
            }
            $failures = $this->hIncrBy($failuresKey, $member, 1);
            $releaseAt = $nowMs + (int) $args[2 + min($failures, count($args) - 3)];
            $this->zAdd($quarantineKey, $releaseAt, $member);
            $this->zRem($dirtyKey, $member);
            $this->zRem($inflightKey, $member);
            $this->hDel($ownersKey, $member);

            return (string) $releaseAt;
        }

        if ($this->failOnSettle) {
            throw new \RuntimeException('Simulated Redis outage during settlement.');
        }

        [$dirtyKey, $inflightKey, $ownersKey] = $keys;
        [$member, $nowMs, $token] = $args;
        $member = (string) $member;
        $nowMs = (int) $nowMs;
        $lease = $this->zScore($inflightKey, $member);
        if ($lease === null || $lease <= $nowMs || ($this->hashes[$ownersKey][$member] ?? null) !== $token) {
            return false;
        }

        $nextScore = 0;
        if (isset($args[3])) {
            $dirty = $this->zsets[$dirtyKey] ?? [];
            $maxScore = $dirty === [] ? 0 : max($dirty);
            $nextScore = max($nowMs + (int) $args[3], $maxScore + 1);
            $this->zAdd($dirtyKey, $nextScore, $member);
        }

        $this->zRem($inflightKey, $member);
        $this->hDel($ownersKey, $member);
        $this->hDel($keys[3], $member);

        return (string) $nextScore;
    }

    public function hIncrBy(string $key, string $field, int $increment): int
    {
        $val = ((int) ($this->hashes[$key][$field] ?? 0)) + $increment;
        $this->hashes[$key][$field] = $val;

        return $val;
    }

    public function hDel(string $key, string $field): int
    {
        if (! isset($this->hashes[$key][$field])) {
            return 0;
        }
        unset($this->hashes[$key][$field]);

        return 1;
    }
}
