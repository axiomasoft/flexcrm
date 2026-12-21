<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\DispatchCampaignRepository;
use Illuminate\Support\Str;

final readonly class ListCampaignDeliveriesQuery
{
    public function __construct(private DispatchCampaignRepository $repository) {}

    /**
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function execute(
        string $campaignId,
        ?string $state = null,
        ?string $cursor = null,
        int $limit = 50,
    ): array {
        if (!Str::isUuid($campaignId)) {
            throw SalesProblems::invalidInput('campaignId must be a valid UUID.');
        }

        return $this->repository->listDeliveries($campaignId, $state, $cursor, $limit);
    }
}
