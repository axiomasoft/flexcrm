<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\DirtySet;

/**
 * Single iteration result of FaultIsolatedWorkerLoop::runOnce().
 */
final readonly class WorkerStepResult
{
    private function __construct(
        public bool $idle,
        public ?string $accountId,
        public int $processedCount,
        public bool $requeuedTail,
        public bool $quarantined,
        public ?int $exitCode,
    ) {}

    public static function idle(): self
    {
        return new self(true, null, 0, false, false, null);
    }

    public static function processed(string $accountId, int $processedCount, bool $requeuedTail): self
    {
        return new self(false, $accountId, $processedCount, $requeuedTail, false, null);
    }

    public static function quarantined(string $accountId, int $exitCode): self
    {
        return new self(false, $accountId, 0, false, true, $exitCode);
    }
}
