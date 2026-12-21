<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgCampaignAttributionRepository;
use Illuminate\Support\Str;

final readonly class AttributeCampaignRequestAction
{
    public function __construct(private PgCampaignAttributionRepository $repository) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(
        string $requestId,
        string $campaignProof,
        string $intakeChannel,
        ?DateTimeImmutable $requestAt = null,
    ): array {
        if (!Str::isUuid($requestId)) {
            throw SalesProblems::invalidInput('requestId must be a valid UUID.');
        }
        if (trim($campaignProof) === '' || trim($intakeChannel) === '') {
            throw SalesProblems::invalidInput('campaignProof and intakeChannel are required.');
        }

        return $this->repository->attachAttributionToRequest(
            requestId: $requestId,
            campaignProof: $campaignProof,
            intakeChannel: $intakeChannel,
            requestAt: $requestAt,
        );
    }
}
