<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\DispatchCampaignRepository;
use Illuminate\Support\Str;

final readonly class RecordCampaignDeliveryOutcomeAction
{
    public function __construct(private DispatchCampaignRepository $repository) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(
        string $attemptId,
        string $eventId,
        string $outcome,
        string $occurredAt,
        ?string $reason = null,
    ): array {
        if (!Str::isUuid($attemptId) || !Str::isUuid($eventId)) {
            throw SalesProblems::invalidInput('attemptId and eventId must be valid UUIDs.');
        }
        if (!in_array($outcome, ['accepted', 'delivered', 'rejected', 'failed', 'uncertain'], true)) {
            throw SalesProblems::invalidInput('Unsupported delivery receipt outcome.');
        }

        return $this->repository->recordOutcome(
            attemptId: $attemptId,
            outcome: $outcome,
            eventId: $eventId,
            occurredAt: $occurredAt,
            reason: $reason,
        );
    }
}
