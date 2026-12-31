<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Consumers;

use FlexCMS\Outbox\Contracts\ConsumedDelivery;
use FlexCMS\Outbox\Contracts\ConsumerHandlerInterface;

final readonly class FilesAclConsumer implements ConsumerHandlerInterface
{
    public function __construct(private FilesOrgAclConsumer $org, private FilesEntityAclConsumer $entities) {}

    public function consumerName(): string
    {
        return 'files';
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $this->org->handle($delivery);
        $this->entities->handle($delivery);
    }
}
