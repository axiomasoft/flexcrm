<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation;

use Closure;

/**
 * Barrier 4: Per-account minute token-bucket quota pacer (`TarifflerQuotaPacer`).
 * Routes overflow bursts (e.g. 10k bulk import) to `IntentWorker` with jitter via `Queue::route()`.
 */
final class TarifflerQuotaPacer
{
    /** @var array<string, array{tokens: int, window_minute: int}> */
    private array $buckets = [];

    /** @var list<array{account_id: string, run_id: string, rule_id: string, entity_ref: string, queue: string, delay_seconds: int}> */
    private array $pacedRoutes = [];

    /**
     * @param (Closure(string, array<string, mixed>, int): void)|null $queueRouter
     */
    public function __construct(
        private readonly int $perMinuteCapacity = 120,
        private readonly ?Closure $queueRouter = null,
    ) {}

    #[\NoDiscard]
    public function consumeOrPace(
        string $accountId,
        string $runId,
        string $ruleId,
        string $entityRef,
        ?int $nowEpochSeconds = null,
    ): bool {
        $now = $nowEpochSeconds ?? time();
        $minute = intdiv($now, 60);

        $bucket = $this->buckets[$accountId] ?? ['tokens' => $this->perMinuteCapacity, 'window_minute' => $minute];
        if ($bucket['window_minute'] !== $minute) {
            $bucket = ['tokens' => $this->perMinuteCapacity, 'window_minute' => $minute];
        }

        if ($bucket['tokens'] > 0) {
            --$bucket['tokens'];
            $this->buckets[$accountId] = $bucket;

            return true;
        }

        // Burst exhausted: pace via IntentWorker with deterministic jitter (5..59s)
        $jitterSeconds = 5 + (crc32($runId) % 55);
        $payload = [
            'account_id' => $accountId,
            'run_id' => $runId,
            'rule_id' => $ruleId,
            'entity_ref' => $entityRef,
            'queue' => 'intent-worker-paced',
            'delay_seconds' => $jitterSeconds,
        ];
        $this->pacedRoutes[] = $payload;

        if ($this->queueRouter !== null) {
            ($this->queueRouter)('intent-worker-paced', $payload, $jitterSeconds);
        }

        return false;
    }

    /**
     * @return list<array{account_id: string, run_id: string, rule_id: string, entity_ref: string, queue: string, delay_seconds: int}>
     */
    #[\NoDiscard]
    public function pacedRoutes(): array
    {
        return $this->pacedRoutes;
    }
}
