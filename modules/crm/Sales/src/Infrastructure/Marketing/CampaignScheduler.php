<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Marketing;

use App\Operations\CrmOperationIntentRepository;
use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;

/**
 * Schedules `sales.campaign.deliver` intents via the F1.11 scoped CRM operation queue.
 */
final readonly class CampaignScheduler
{
    public function __construct(
        private CrmOperationIntentRepository $intents,
        private CampaignDeliveryWorker $worker,
    ) {}

    /**
     * Enqueue one `sales.campaign.deliver` intent per pending recipient in a run.
     *
     * @param list<array<string, mixed>> $recipients
     * @return list<array<string, mixed>>
     */
    public function scheduleRecipients(
        string $campaignId,
        string $runId,
        string $channel,
        string $templateRevisionId,
        array $recipients,
        ?DateTimeImmutable $availableAt = null,
    ): array {
        $scheduled = [];
        foreach ($recipients as $rec) {
            if (($rec['state'] ?? 'pending') !== 'pending') {
                continue;
            }
            $campaignRecipientId = (string) $rec['id'];
            $attemptId = UuidV7::generate();
            $key = 'sales.campaign.deliver:'.$attemptId;
            $payload = [
                'campaign_id' => strtolower($campaignId),
                'run_id' => strtolower($runId),
                'campaign_recipient_id' => strtolower($campaignRecipientId),
                'recipient_id' => strtolower((string) $rec['recipientId']),
                'attempt_id' => $attemptId,
                'channel' => $channel,
                'template_revision_id' => strtolower($templateRevisionId),
            ];

            $intent = $this->intents->enqueue(
                handler: $this->worker,
                subjectId: $campaignRecipientId,
                key: $key,
                input: $payload,
                snapshot: $payload,
                scheduledAt: $availableAt,
            );

            $scheduled[] = [
                'campaignRecipientId' => $campaignRecipientId,
                'attemptId' => $attemptId,
                'operationId' => (string) ($intent['operation_id'] ?? $attemptId),
                'state' => (string) ($intent['state'] ?? 'pending'),
            ];
        }

        return $scheduled;
    }
}
