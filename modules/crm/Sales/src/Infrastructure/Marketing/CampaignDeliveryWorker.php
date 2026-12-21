<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Marketing;

use App\Operations\CrmOperationIntentHandler;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\DispatchCampaignRepository;

/**
 * Registered F1.11 handler for `sales.campaign.deliver`.
 * Establishes the recipient admission point inside DB, then performs simulator transport OUTSIDE DB (S04).
 */
final readonly class CampaignDeliveryWorker implements CrmOperationIntentHandler
{
    public const KIND = 'sales.campaign.deliver';

    public function __construct(
        private DispatchCampaignRepository $repository,
        private CampaignTransportSimulator $simulator,
    ) {}

    public function kind(): string
    {
        return self::KIND;
    }

    public function maxReconciliationAttempts(): int
    {
        return 5;
    }

    public function authorize(ScopeContext $scope, string $actorId, string $subjectId, string $action): void
    {
        if ($scope->scopeId === null || $scope->scopeMode->isSystem()) {
            throw SalesProblems::fromCode('authorization_denied', 403, 'Campaign delivery requires a verified company scope.');
        }
    }

    /**
     * Reconcile by original attempt_id against the transport simulator.
     * Returns null only when the simulator authoritatively has no record of this attempt.
     */
    public function reconcile(array $command, int $deadlineNs): ?array
    {
        $payload = $command['payload'] ?? [];
        $attemptId = (string) ($payload['attempt_id'] ?? $command['operation_id']);
        $found = $this->simulator->reconcile($attemptId);
        if ($found === null) {
            return null;
        }

        return $this->mapSimulatorResult($attemptId, $found);
    }

    /**
     * Admit the attempt under recipient lock, then submit to the simulator OUTSIDE the DB transaction.
     */
    public function submit(array $command, int $deadlineNs): array
    {
        $payload = $command['payload'] ?? [];
        $runId = (string) ($payload['run_id'] ?? '');
        $campaignRecipientId = (string) ($payload['campaign_recipient_id'] ?? $command['subject_id']);
        $recipientId = (string) ($payload['recipient_id'] ?? '');
        $attemptId = (string) ($payload['attempt_id'] ?? $command['operation_id']);
        $channel = (string) ($payload['channel'] ?? 'email');
        $templateRevisionId = (string) ($payload['template_revision_id'] ?? '');

        // Step 1: Admission point in DB transaction (checks run pause/cancel + live consent/suppression)
        $admission = $this->repository->admitDeliveryAttempt($runId, $campaignRecipientId, $attemptId);
        if (!$admission['admitted']) {
            return [
                'state' => 'cancelled',
                'error_code' => (string) ($admission['reason'] ?? 'excluded'),
            ];
        }

        // Step 2: External/simulator transport call OUTSIDE DB transaction (S04)
        $result = $this->simulator->submit(
            attemptId: $attemptId,
            recipientId: $recipientId,
            channel: $channel,
            templateRevisionId: $templateRevisionId,
        );

        return $this->mapSimulatorResult($attemptId, $result);
    }

    /**
     * Project the verified outcome into sales.campaign_recipients.
     */
    public function project(array $command, array $outcome): void
    {
        $payload = $command['payload'] ?? [];
        $attemptId = (string) ($payload['attempt_id'] ?? $command['operation_id']);
        $state = (string) ($outcome['state'] ?? 'uncertain');

        if ($state === 'cancelled') {
            return;
        }

        $mapped = match ($state) {
            'succeeded' => 'accepted',
            'failed' => 'failed',
            default => 'uncertain',
        };

        $this->repository->recordOutcome(
            attemptId: $attemptId,
            outcome: $mapped,
            reason: isset($outcome['error_code']) ? (string) $outcome['error_code'] : null,
        );
    }

    /**
     * Convenience method for direct single-attempt execution + projection in tests/workers.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function processAttempt(array $payload, int $deadlineNs = PHP_INT_MAX): array
    {
        $command = [
            'operation_id' => (string) $payload['attempt_id'],
            'subject_id' => (string) $payload['campaign_recipient_id'],
            'actor_id' => (string) ($payload['actor_id'] ?? $payload['recipient_id']),
            'input_digest' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            'payload' => $payload,
        ];

        $reconciled = $this->reconcile($command, $deadlineNs);
        $outcome = $reconciled ?? $this->submit($command, $deadlineNs);
        $this->project($command, $outcome);

        return $outcome;
    }

    /**
     * @param array{state: string, receiptDigest: string, errorCode: ?string} $result
     * @return array{state: 'succeeded'|'failed'|'cancelled'|'uncertain', result_ref?: string, receipt_digest?: string, error_code?: string}
     */
    private function mapSimulatorResult(string $attemptId, array $result): array
    {
        return match ($result['state']) {
            'accepted', 'delivered' => [
                'state' => 'succeeded',
                'result_ref' => strtolower($attemptId),
                'receipt_digest' => $result['receiptDigest'],
            ],
            'failed' => [
                'state' => 'failed',
                'result_ref' => strtolower($attemptId),
                'receipt_digest' => $result['receiptDigest'],
                'error_code' => $result['errorCode'] ?? 'simulator_rejected',
            ],
            default => [
                'state' => 'uncertain',
                'result_ref' => strtolower($attemptId),
                'receipt_digest' => $result['receiptDigest'],
                'error_code' => $result['errorCode'] ?? 'simulator_uncertain',
            ],
        };
    }
}
