<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Outbox\Contracts\OutboxPublishReceipt;
use FlexChassis\Outbox\Writer\OutboxWriter;
use Illuminate\Database\ConnectionInterface;
use LogicException;

/** Delivery membership and ordering come from the compiled CRM module registrations. */
final readonly class CrmEventSubscriptions
{
    /** @var array<string, array<string, array{handlerClass: class-string, orderedByAggregate: bool, maxBatchSize: int}>> */
    private array $byEvent;

    public function __construct(array $modules, private OutboxWriter $writer = new OutboxWriter(rejectFloats: true))
    {
        $byEvent = [];
        foreach ($modules as $module) {
            foreach ($module['event_consumers'] as $registration) {
                $byEvent[$registration['eventType']][$registration['consumerName']] = $registration;
            }
        }
        $this->byEvent = $byEvent;
    }

    /** @return array{handlerClass: class-string, orderedByAggregate: bool, maxBatchSize: int} */
    public function registration(string $event, string $consumer): array
    {
        return $this->byEvent[$event][$consumer] ?? throw new LogicException('Missing CRM event consumer registration.');
    }

    #[\NoDiscard]
    public function write(ConnectionInterface $db, EventEnvelope $envelope): OutboxPublishReceipt
    {
        $targets = $this->byEvent[$envelope->eventType] ?? [];
        return $this->writer->write(
            $db, $envelope, array_keys($targets),
            assignOrderingSequence: in_array(true, array_column($targets, 'orderedByAggregate'), true),
        );
    }
}
