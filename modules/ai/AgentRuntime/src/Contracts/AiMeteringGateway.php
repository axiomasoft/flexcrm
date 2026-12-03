<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

use Closure;

interface AiMeteringGateway
{
    /** @param array<string, int|string|null> $context @param array<string, mixed> $bounds @return array<string, mixed> */
    public function preview(array $context, array $bounds): array;

    /** @param array<string, int|string|null> $context @param array<string, mixed> $bounds @return array<string, mixed> */
    public function reserve(array $context, string $attemptKey, array $bounds): array;

    /**
     * The provider callback applies the authorized limits and uses the committed effect key as its Idempotency-Key.
     * It returns the physical call ID and confirmed usage. Recovery looks up the same effect key.
     *
     * @param array<string, int|string|null> $context
     * @param array<string, mixed> $reservation
     * @param Closure(string, array<string, int>): array<string, mixed> $provider
     * @return array<string, mixed>
     */
    public function dispatch(array $context, string $runId, array $reservation, Closure $provider): array;
}
