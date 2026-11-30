<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Quotas;

use DateTimeImmutable;

final readonly class StorageSampleBatch
{
    public function __construct(
        public string $accountId,
        public string $operationId,
        public string $idempotencyKey,
        public string $inputHash,
        public DateTimeImmutable $sampledAt,
        public string $sourceSeq,
        public string $activeWindowId,
        public string $legalHoldWindowId,
        public string $activeBytes,
        public string $legalHoldBytes,
    ) {}
}
