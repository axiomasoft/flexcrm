<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports;

use FlexChassis\Wire\Signing\WireContext;

final readonly class ModelDispatch
{
    /** @param array<string, mixed> $reservation */
    public function __construct(
        public string $runId,
        public WireContext $identity,
        public array $reservation,
        public string $deployment,
        public string $model,
        public string $traceparent,
        public int $deadline,
        public bool $allowsMaskedEgress = false,
        public string $operation = 'chat',
    ) {}
}
