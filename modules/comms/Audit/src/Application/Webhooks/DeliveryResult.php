<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks;

final readonly class DeliveryResult
{
    public function __construct(
        public ?int $status,
        public ?string $error = null,
        public ?int $retryAfterSeconds = null,
        public bool $uncertain = false,
    ) {}
}
