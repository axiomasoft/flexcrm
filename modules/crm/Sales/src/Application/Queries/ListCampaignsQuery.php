<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\DispatchCampaignRepository;

final readonly class ListCampaignsQuery
{
    public function __construct(private DispatchCampaignRepository $repository) {}

    /**
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function execute(?string $state = null, ?string $cursor = null, int $limit = 50): array
    {
        return $this->repository->listCampaigns($state, $cursor, $limit);
    }
}
