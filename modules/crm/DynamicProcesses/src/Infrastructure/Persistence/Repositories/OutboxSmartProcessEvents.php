<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories;

use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessEvents;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

final class OutboxSmartProcessEvents implements SmartProcessEvents
{
    public function publish(ConnectionInterface $db, PreparedAuthorization $auth, string $slug, string $event, stdClass $record, array $metadata = []): void
    {
        $writer = new OutboxWriter(rejectFloats: true);
        $envelope = $writer->buildEnvelope(
            (string) Str::uuid7(), "sp.$slug.$event", 'crm', 'intra_account', $auth->accountId,
            $auth->companyId, 'company', $auth->companyId, 'human', $auth->actorId, $auth->activeRoleId,
            "sp:$slug:".$record->id, $record->version, $record->version,
            '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00',
            ['company_id' => $auth->companyId, 'entity_def_id' => $record->entity_def_id, 'record_id' => $record->id] + $metadata,
        );
        if ($writer->write($db, $envelope, ['comms', 'ai'])->eventId !== $envelope->eventId) {
            throw new LogicException('The outbox receipt does not match the Smart Process event.');
        }
    }
}
