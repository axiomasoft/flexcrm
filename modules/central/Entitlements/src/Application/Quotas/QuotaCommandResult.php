<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Quotas;

final readonly class QuotaCommandResult
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public array $data,
        public bool $replayed = false,
    ) {}
}
