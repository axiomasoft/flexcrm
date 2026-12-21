<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\DispatchCampaignRepository;
use Illuminate\Support\Str;

final readonly class SaveCampaignAction
{
    public function __construct(private DispatchCampaignRepository $repository) {}

    /**
     * @return array<string, mixed>
     */
    public function create(
        string $name,
        string $segmentId,
        int $segmentVersion,
        string $ownerId,
        string $listId,
        string $channel,
        string $purpose,
        ?string $templateRevisionId = null,
        ?string $scheduledAt = null,
    ): array {
        $trimmed = trim($name);
        if ($trimmed === '' || strlen($trimmed) > 200) {
            throw SalesProblems::invalidInput('Campaign name must be between 1 and 200 characters.');
        }
        if (!Str::isUuid($segmentId) || !Str::isUuid($listId) || !Str::isUuid($ownerId)) {
            throw SalesProblems::invalidInput('segmentId, listId, and ownerId must be valid UUIDs.');
        }
        if ($templateRevisionId !== null && !Str::isUuid($templateRevisionId)) {
            throw SalesProblems::invalidInput('templateRevisionId must be a valid UUID.');
        }
        if (!in_array($channel, DispatchCampaignRepository::ALLOWED_CHANNELS, true)) {
            throw SalesProblems::invalidInput('Unsupported marketing channel.');
        }
        if (preg_match('/\A[a-z][a-z0-9_.-]{1,63}\z/', $purpose) !== 1) {
            throw SalesProblems::invalidInput('Invalid marketing purpose format.');
        }
        if ($segmentVersion < 1) {
            throw SalesProblems::invalidInput('segmentVersion must be >= 1.');
        }

        return $this->repository->createCampaign(
            name: $trimmed,
            segmentId: $segmentId,
            segmentVersion: $segmentVersion,
            ownerId: $ownerId,
            listId: $listId,
            channel: $channel,
            purpose: $purpose,
            templateRevisionId: $templateRevisionId,
            scheduledAt: $scheduledAt,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function update(
        string $campaignId,
        int $expectedVersion,
        ?string $templateRevisionId = null,
        ?int $segmentVersion = null,
        ?string $scheduledAt = null,
        ?string $name = null,
    ): array {
        if (!Str::isUuid($campaignId) || $expectedVersion < 1) {
            throw SalesProblems::invalidInput('Invalid campaignId or expectedVersion.');
        }
        if ($templateRevisionId !== null && !Str::isUuid($templateRevisionId)) {
            throw SalesProblems::invalidInput('templateRevisionId must be a valid UUID.');
        }
        if ($segmentVersion !== null && $segmentVersion < 1) {
            throw SalesProblems::invalidInput('segmentVersion must be >= 1.');
        }
        if ($name !== null && (trim($name) === '' || strlen(trim($name)) > 200)) {
            throw SalesProblems::invalidInput('Campaign name must be between 1 and 200 characters.');
        }

        return $this->repository->updateCampaign(
            campaignId: $campaignId,
            expectedVersion: $expectedVersion,
            templateRevisionId: $templateRevisionId,
            segmentVersion: $segmentVersion,
            scheduledAt: $scheduledAt,
            name: $name,
        );
    }
}
