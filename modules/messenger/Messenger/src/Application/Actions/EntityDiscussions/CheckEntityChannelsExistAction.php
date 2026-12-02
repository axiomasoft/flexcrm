<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions;

use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class CheckEntityChannelsExistAction
{
    public function __construct(private MessengerTransaction $transactions, private EntityChannelRepository $channels) {}

    /** @param list<EntityReference> $entities */
    public function handle(MessengerAccess $access, array $entities): array
    {
        return $this->transactions->run($access->scope, fn () => $this->channels->existsBatch($access->companyId, $entities));
    }
}
