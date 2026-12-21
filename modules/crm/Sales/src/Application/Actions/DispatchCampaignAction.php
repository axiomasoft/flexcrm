<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Sales\Application\Dtos\DispatchCampaignInput;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Marketing\CampaignScheduler;
use FlexCrm\Modules\Sales\Infrastructure\Marketing\CampaignTransportSimulator;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\DispatchCampaignRepository;
use Illuminate\Support\Str;

final readonly class DispatchCampaignAction
{
    public function __construct(
        private DispatchCampaignRepository $repository,
        private CampaignScheduler $scheduler,
        private CampaignTransportSimulator $simulator,
    ) {}

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    public function execute(DispatchCampaignInput $input): array
    {
        if (!Str::isUuid($input->campaignId) || $input->expectedVersion < 1) {
            throw SalesProblems::invalidInput('Invalid campaignId or expectedVersion.');
        }

        return match ($input->action) {
            'test' => $this->handleTest($input),
            'start' => $this->handleStart($input),
            'pause' => ['status' => 200, 'data' => $this->repository->transitionRunState($input->campaignId, $input->expectedVersion, 'paused')],
            'resume' => ['status' => 200, 'data' => $this->repository->transitionRunState($input->campaignId, $input->expectedVersion, 'running')],
            'cancel' => ['status' => 200, 'data' => $this->repository->transitionRunState($input->campaignId, $input->expectedVersion, 'cancelled')],
            'retry_failed' => $this->handleRetryFailed($input),
            default => throw SalesProblems::invalidInput("Unsupported campaign command action '{$input->action}'."),
        };
    }

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    private function handleTest(DispatchCampaignInput $input): array
    {
        $campaign = $this->repository->readCampaignBasic($input->campaignId);
        if ($campaign === null) {
            throw SalesProblems::fromCode('campaign_not_found', 404, 'Campaign not found.');
        }
        if ($campaign['templateRevisionId'] === null) {
            throw SalesProblems::fromCode('template_required', 422, 'Campaign requires an approved template revision.');
        }

        $preview = $this->simulator->previewTest(
            campaignId: (string) $campaign['id'],
            channel: (string) $campaign['channel'],
            templateRevisionId: (string) $campaign['templateRevisionId'],
            fixtureId: $input->fixtureId ?? 'default-fixture',
            variables: $input->variables,
        );

        return ['status' => 200, 'data' => $preview];
    }

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    private function handleStart(DispatchCampaignInput $input): array
    {
        $operationId = $input->operationId !== null && Str::isUuid($input->operationId)
            ? strtolower($input->operationId)
            : UuidV7::generate();

        $started = $this->repository->startRun(
            campaignId: $input->campaignId,
            expectedVersion: $input->expectedVersion,
            previewDigest: $input->previewDigest,
            operationId: $operationId,
        );

        $campaign = $this->repository->readCampaignBasic($input->campaignId);
        $scheduled = [];
        if (!$started['idempotentReplay'] && $campaign !== null) {
            $availableAt = $campaign['scheduledAt'] !== null ? new DateTimeImmutable((string) $campaign['scheduledAt']) : null;
            $scheduled = $this->scheduler->scheduleRecipients(
                campaignId: (string) $campaign['id'],
                runId: (string) $started['run']['id'],
                channel: (string) $campaign['channel'],
                templateRevisionId: (string) $campaign['templateRevisionId'],
                recipients: $started['recipients'],
                availableAt: $availableAt,
            );
        }

        return [
            'status' => 202,
            'data' => [
                'operationId' => $operationId,
                'run' => $started['run'],
                'recipients' => $started['recipients'],
                'scheduledIntents' => $scheduled,
                'idempotentReplay' => $started['idempotentReplay'],
            ],
        ];
    }

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    private function handleRetryFailed(DispatchCampaignInput $input): array
    {
        $prepared = $this->repository->prepareRetryFailed(
            campaignId: $input->campaignId,
            expectedVersion: $input->expectedVersion,
            failedAttemptIds: $input->failedAttemptIds,
        );

        $campaign = $this->repository->readCampaignBasic($input->campaignId);
        $scheduled = [];
        if ($campaign !== null && $prepared['retried'] !== []) {
            $runId = (string) $prepared['retried'][0]['runId'];
            $scheduled = $this->scheduler->scheduleRecipients(
                campaignId: (string) $campaign['id'],
                runId: $runId,
                channel: (string) $campaign['channel'],
                templateRevisionId: (string) $campaign['templateRevisionId'],
                recipients: array_map(static fn (array $r): array => $r + ['state' => 'pending'], $prepared['retried']),
            );
        }

        return [
            'status' => 202,
            'data' => [
                'retriedCount' => count($prepared['retried']),
                'skippedUncertain' => $prepared['skippedUncertain'],
                'excludedOnRecheck' => $prepared['excludedOnRecheck'],
                'scheduledIntents' => $scheduled,
            ],
        ];
    }
}
