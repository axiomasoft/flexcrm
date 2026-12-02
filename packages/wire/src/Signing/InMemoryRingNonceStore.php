<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Signing;

use Closure;
use InvalidArgumentException;
use RuntimeException;

final class InMemoryRingNonceStore implements NonceReplayStoreInterface
{
    /** @var array<string, int> key => expiresAtNs */
    private array $seen = [];
    /** @var Closure(): int */
    private readonly Closure $nowNs;

    /** @param (Closure(): int)|null $nowNs */
    public function __construct(
        private readonly int $maxEntries = 16_384,
        ?Closure $nowNs = null,
    ) {
        if ($maxEntries < 1) {
            throw new InvalidArgumentException('Nonce ring capacity must be positive.');
        }
        $this->nowNs = $nowNs ?? static fn (): int => (int) hrtime(true);
    }

    public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
    {
        if ($ttlMs < 1) {
            throw new RuntimeException('Nonce TTL must be positive.');
        }

        $now = ($this->nowNs)();
        $key = $namespace.':'.$nonce;

        if (isset($this->seen[$key]) && $this->seen[$key] > $now) {
            return false;
        }

        foreach ($this->seen as $k => $exp) {
            if ($exp <= $now) {
                unset($this->seen[$k]);
            } else {
                break;
            }
        }

        if (count($this->seen) >= $this->maxEntries) {
            foreach ($this->seen as $k => $exp) {
                if ($exp <= $now) {
                    unset($this->seen[$k]);
                }
            }
        }

        while (count($this->seen) >= $this->maxEntries) {
            array_shift($this->seen);
        }

        $this->seen[$key] = $now + $ttlMs * 1_000_000;

        return true;
    }
}
