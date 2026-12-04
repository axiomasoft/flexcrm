<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Events;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;

/**
 * Outbox domain event emitted after Workflows approval completes and finalizes a deal as `won` (`sales.deal.won.v1`).
 */
final readonly class DealWonFinalized implements DomainEvent
{
    public const string EVENT_TYPE = 'sales.deal.won.v1';

    private string $eventId;

    private DateTimeImmutable $occurredAt;

    public function __construct(
        public string $accountId,
        public string $companyId,
        public string $dealId,
        public string $pipelineId,
        public string $stageId,
        public ?string $clientCompanyId,
        public string $ownerUserId,
        public int $amountMinor,
        public string $amountCurrency,
        public string $closedAt,
        public ?string $workflowExecutionId = null,
        ?string $eventId = null,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->eventId = $eventId ?? UuidV7::generate();
        $this->occurredAt = ($occurredAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    }

    public function eventId(): string
    {
        return $this->eventId;
    }

    public function eventType(): string
    {
        return self::EVENT_TYPE;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function orderingKey(): string
    {
        return 'sales:deal:'.$this->dealId;
    }

    public function payload(): array
    {
        return [
            'account_id' => $this->accountId,
            'company_id' => $this->companyId,
            'deal_id' => $this->dealId,
            'pipeline_id' => $this->pipelineId,
            'stage_id' => $this->stageId,
            'client_company_id' => $this->clientCompanyId,
            'owner_user_id' => $this->ownerUserId,
            'amount_minor' => $this->amountMinor,
            'amount_currency' => $this->amountCurrency,
            'closed_at' => $this->closedAt,
            'workflow_execution_id' => $this->workflowExecutionId,
        ];
    }
}
