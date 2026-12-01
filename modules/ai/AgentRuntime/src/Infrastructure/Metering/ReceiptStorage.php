<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

interface ReceiptStorage
{
    /** @param array<string, mixed> $receipt */
    public function persist(string $effectKey, array $receipt): string;

    public function assertOutsideTransaction(): void;
}
