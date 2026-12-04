<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Events;

use DateTimeImmutable;

final readonly class AppInstalledV1
{
    public const string EVENT_TYPE = 'vertical_host.app.installed.v1';

    public function __construct(
        public string $installedAppId,
        public string $accountId,
        public string $appCode,
        public string $slug,
        public string $deliveryTier,
        public string $tariffSlot,
        public string $installedVersion,
        public string $seedChecksumSha256,
        public string $actorId,
        public DateTimeImmutable $occurredAt,
    ) {}
}
