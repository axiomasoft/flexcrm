<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Outbox;

use FlexCMS\Outbox\Contracts\ConsumedDelivery;
use FlexCMS\Outbox\Contracts\ConsumerHandlerInterface;

final readonly class CommsEventConsumer implements ConsumerHandlerInterface
{
    public function __construct(private NotificationEvents $notifications, private ConsumerHandlerInterface $feed,
        private ?ConsumerHandlerInterface $erasure = null) {}

    public function consumerName(): string
    {
        return 'comms';
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $this->notifications->handleRevocation($delivery);
        $this->feed->handle($delivery);
        $this->erasure?->handle($delivery);
    }
}
