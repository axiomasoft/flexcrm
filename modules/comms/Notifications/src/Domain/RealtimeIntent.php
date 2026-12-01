<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Domain;

final readonly class RealtimeIntent
{
    public function __construct(
        public string $id,
        public string $lease,
        public bool $notification,
        public string $account,
        public string $recipient,
        public string $sourceEvent,
        public ?string $company,
        public string $event,
        public string $delivery,
        public ?string $space = null,
        public ?string $channel = null,
        public ?int $version = null,
    ) {}
}
