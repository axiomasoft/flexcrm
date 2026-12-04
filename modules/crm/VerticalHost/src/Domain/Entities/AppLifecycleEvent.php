<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;

final readonly class AppLifecycleEvent
{
    /**
     * @param array<string, mixed> $detailsJson
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public string $installedAppId,
        public AppLifecycleState $fromState,
        public AppLifecycleState $toState,
        public string $operationId,
        public string $idempotencyKey,
        public string $actorId,
        public string $reasonCode,
        public array $detailsJson,
        public DateTimeImmutable $occurredAt,
    ) {}
}
