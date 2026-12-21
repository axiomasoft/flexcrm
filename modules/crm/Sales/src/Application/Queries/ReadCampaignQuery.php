<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\DispatchCampaignRepository;
use Illuminate\Support\Str;

final readonly class ReadCampaignQuery
{
    public function __construct(private DispatchCampaignRepository $repository) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(string $campaignId): array
    {
        if (!Str::isUuid($campaignId)) {
            throw SalesProblems::invalidInput('campaignId must be a valid UUID.');
        }

        return $this->repository->readCampaign($campaignId);
    }
}
