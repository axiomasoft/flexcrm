<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Outbox;

use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowEvents;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowActor;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class OutboxWorkflowEvents implements WorkflowEvents
{
    public function emit(ConnectionInterface $db, WorkflowActor $actor, string $event, string $key, int $revision, array $payload): void
    {
        $writer = new OutboxWriter(rejectFloats: true);
        $envelope = $writer->buildEnvelope(
            (string) Str::uuid7(), $event, 'crm', 'intra_account', $actor->accountId, $actor->companyId,
            'company', $actor->companyId, $actor->actorType, $actor->actorId, $actor->roleId,
            $key, $revision, $revision,
            $actor->actorType === 'system' ? null : '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00',
            ['company_id' => $actor->companyId] + $payload,
        );
        if ($writer->write($db, $envelope, ['comms'])->eventId !== $envelope->eventId) {
            throw new \LogicException('The outbox receipt does not match the workflow event.');
        }
    }
}
