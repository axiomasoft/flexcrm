<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

use FlexChassis\Kernel\Events\DomainEvent;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Pure role contract for `sales.deals` and `sales.deal_quote_snapshots` persistence with OCC.
 *
 * @phpstan-type DealRecord array<string, mixed>
 */
interface DealRepository
{
    /**
     * @return DealRecord|null
     */
    #[\NoDiscard]
    public function findById(string $companyId, string $dealId): ?array;

    /**
     * @return DealRecord|null
     */
    #[\NoDiscard]
    public function findForUpdate(string $companyId, string $dealId): ?array;

    /**
     * @param array<string, mixed> $attributes
     * @return DealRecord
     */
    #[\NoDiscard]
    public function create(array $attributes, OperationContext $ctx): array;

    /**
     * Optimistic concurrency update (`version = version + 1 WHERE id = :id AND version = :expected_version`).
     * Throws `DomainProblem` conflict (`sales.version_conflict`) when zero rows match.
     *
     * @param array<string, mixed> $changes
     * @return DealRecord
     */
    #[\NoDiscard]
    public function saveWithVersion(string $companyId, string $dealId, int $expectedVersion, array $changes): array;

    /**
     * Guarded state/stage transition executed inside `StateMachine::fire()`.
     *
     * @param array<string, mixed> $changes
     * @return DealRecord
     */
    #[\NoDiscard]
    public function saveStageTransition(string $companyId, string $dealId, int $expectedVersion, array $changes): array;

    /**
     * Upserts a commercial quote snapshot (`sales.deal_quote_snapshots`).
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function saveQuoteSnapshot(array $snapshot): array;

    /**
     * Publishes a Sales domain event to the transactional Outbox inside the active transaction.
     */
    public function publishEvent(DomainEvent $event, OperationContext $ctx): void;

    /**
     * @return list<DealRecord>
     */
    #[\NoDiscard]
    public function search(string $companyId, ?string $query = null, ?string $pipelineId = null, ?string $stageId = null, int $limit = 25, ?string $after = null): array;

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function pipelineAnalytics(string $companyId, ?string $pipelineId = null): array;
}
