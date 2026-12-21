<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgCampaignAttributionRepository;
use Illuminate\Support\Str;

final readonly class RecordCampaignClickReceiptAction
{
    public function __construct(private PgCampaignAttributionRepository $repository) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(
        string $attemptId,
        string $eventId,
        string $occurredAt,
        ?string $intakeChannel = null,
    ): array {
        if (!Str::isUuid($attemptId) || !Str::isUuid($eventId)) {
            throw SalesProblems::invalidInput('attemptId and eventId must be valid UUIDs.');
        }

        return $this->repository->recordClickReceipt(
            attemptId: $attemptId,
            eventId: $eventId,
            occurredAt: $occurredAt,
            intakeChannel: $intakeChannel,
        );
    }
}
