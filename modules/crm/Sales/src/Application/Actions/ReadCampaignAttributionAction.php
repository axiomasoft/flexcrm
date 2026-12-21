<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgCampaignAttributionRepository;
use Illuminate\Support\Str;

final readonly class ReadCampaignAttributionAction
{
    public function __construct(private PgCampaignAttributionRepository $repository) {}

    /**
     * @param ?list<string> $visibleRequestIds
     * @param ?list<string> $visibleDealIds
     * @return array<string, mixed>
     */
    public function execute(
        string $campaignId,
        ?string $from = null,
        ?string $until = null,
        ?string $channel = null,
        ?string $cursor = null,
        int $limit = 25,
        bool $canViewAmounts = true,
        ?array $visibleRequestIds = null,
        ?array $visibleDealIds = null,
    ): array {
        if (!Str::isUuid($campaignId)) {
            throw SalesProblems::invalidInput('campaignId must be a valid UUID.');
        }
        if ($channel !== null && !in_array($channel, ['email', 'sms', 'messenger', 'voice'], true)) {
            throw SalesProblems::invalidInput('Unsupported channel filter.');
        }

        return $this->repository->readAttribution(
            campaignId: $campaignId,
            from: $from,
            until: $until,
            channel: $channel,
            cursor: $cursor,
            limit: $limit,
            canViewAmounts: $canViewAmounts,
            visibleRequestIds: $visibleRequestIds,
            visibleDealIds: $visibleDealIds,
        );
    }
}
