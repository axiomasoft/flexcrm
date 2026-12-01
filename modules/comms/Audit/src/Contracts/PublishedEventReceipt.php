<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Contracts;

final readonly class PublishedEventReceipt
{
    /** @param list<string> $consumers */
    public function __construct(
        public string $eventId,
        public string $createdAtRaw,
        public int $occurredAtMs,
        public bool $signaled,
        public array $consumers,
    ) {}
}
