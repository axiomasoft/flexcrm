<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Support;

use FlexChassis\Outbox\DirtySet\DirtySetRedisInterface;

/**
 * Deterministic in-memory Redis 7 ZSET + Lua ZMPOP simulator for offline unit tests.
 */
final class InMemoryDirtySetRedis implements DirtySetRedisInterface
{
    /** @var array<string, array<string, int>> */
    public array $zsets = [];

    /** @var array<string, array<string, int>> */
    public array $hashes = [];

    public bool $failOnZAddNx = false;

    public bool $failOnQuarantine = false;

    public int $lastBudgetMs = 0;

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
        if (str_contains($script, 'ZMPOP')) {
            [$dirtyKey, $inflightKey, $quarantineKey, $ownersKey] = $keys;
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
                    $this->zAddNx($dirtyKey, $nowMs, $member);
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
                $this->zAddNx($dirtyKey, $nowMs, $member);
                $released++;
            }

            // 3. ZMPOP MIN COUNT 1, preserving signals blocked by a lease or quarantine.
            $skipped = [];
            $claim = false;
            foreach ($this->zRangeWithScores($dirtyKey, 0, 63) as $member => $dirtyScore) {
                $member = (string) $member;
                $this->zRem($dirtyKey, $member);
                if ($this->zScore($inflightKey, $member) > $nowMs || $this->zScore($quarantineKey, $member) > $nowMs) {
                    $skipped[$member] = $dirtyScore;

                    continue;
                }
                $this->zRem($quarantineKey, $member);
                $expiresAt = $nowMs + $inflightTtlMs;
                $this->zAdd($inflightKey, $expiresAt, $member);
                $this->hashes[$ownersKey][$member] = (string) $args[3];
                $claim = [$member, (string) $dirtyScore, (string) $expiresAt];
                break;
            }

            foreach ($skipped as $member => $dirtyScore) {
                $this->zAdd($dirtyKey, $dirtyScore, (string) $member);
            }

            return $claim;
        }

        [$dirtyKey, $inflightKey, $ownersKey] = $keys;
        [$member, $nowMs, $token] = $args;
        $member = (string) $member;
        $nowMs = (int) $nowMs;
        $lease = $this->zScore($inflightKey, $member);
        if ($lease === null || $lease <= $nowMs || ($this->hashes[$ownersKey][$member] ?? null) !== $token) {
            return false;
        }

        if (str_contains($script, 'HINCRBY')) {
            if ($this->failOnQuarantine) {
                throw new \RuntimeException('Simulated Redis outage during quarantine.');
            }
            [, , , $quarantineKey, $failuresKey] = $keys;
            $failures = $this->hIncrBy($failuresKey, $member, 1);
            $releaseAt = $nowMs + (int) $args[2 + min($failures, count($args) - 3)];
            $this->zAdd($quarantineKey, $releaseAt, $member);
            $this->zRem($dirtyKey, $member);
            $this->zRem($inflightKey, $member);
            $this->hDel($ownersKey, $member);

            return (string) $releaseAt;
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
        $val = ($this->hashes[$key][$field] ?? 0) + $increment;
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
