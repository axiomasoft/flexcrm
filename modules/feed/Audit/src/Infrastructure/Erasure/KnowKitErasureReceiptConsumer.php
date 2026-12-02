<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Erasure;

use Closure;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Contracts\{ConsumedDelivery, ConsumerHandlerInterface};
use FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgErasureJobs;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final readonly class KnowKitErasureReceiptConsumer implements ConsumerHandlerInterface
{
    /** @param Closure(EventEnvelope): ScopeContext $scopeFor */
    public function __construct(private PgErasureJobs $jobs, private Closure $scopeFor) {}

    public function consumerName(): string
    {
        return 'audit.erasure_receipts';
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        if ($event->eventType !== 'ai.erasure.completed') {
            return;
        }

        $job = $event->payload['erasure_job_id'] ?? null;
        $operation = $event->payload['erasure_op_id'] ?? null;
        if ($event->producerCell !== 'ai' || $event->actorType !== 'system' || $event->routingScope !== 'intra_account'
            || $event->eventId !== $delivery->eventId || $event->schemaVersion !== 1 || $event->scopeId === null
            || !is_string($job) || !Uuid::isValid($job) || !is_string($operation) || !Uuid::isValid($operation)) {
            throw new RuntimeException('Invalid KnowKit erasure completion envelope.');
        }

        $this->jobs->completeKnowKit(($this->scopeFor)($event), $job, $operation);
    }
}
