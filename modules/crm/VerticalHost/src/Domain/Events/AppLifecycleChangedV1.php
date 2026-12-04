<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Events;

use DateTimeImmutable;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;

final readonly class AppLifecycleChangedV1
{
    public const string EVENT_TYPE = 'vertical_host.app.lifecycle_changed.v1';

    public function __construct(
        public string $installedAppId,
        public string $accountId,
        public string $slug,
        public AppLifecycleState $fromState,
        public AppLifecycleState $toState,
        public string $operationId,
        public string $reasonCode,
        public string $actorId,
        public DateTimeImmutable $occurredAt,
    ) {}
}
