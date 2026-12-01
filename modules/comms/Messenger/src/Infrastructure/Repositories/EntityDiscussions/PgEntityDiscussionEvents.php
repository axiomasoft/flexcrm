<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions;

use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookOutboxConsumer;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityDiscussionEvents;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Ramsey\Uuid\Uuid;

final readonly class PgEntityDiscussionEvents implements EntityDiscussionEvents
{
    public function __construct(private DatabaseManager $database) {}

    public function enqueue(MessengerAccess $access, string $event, string $stream, int $sequence, array $payload): void
    {
        $db = $this->database->connection('pgsql');
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Comms outbox writes require a transaction.');
        }
        $writer = new OutboxWriter(rejectFloats: true);
        $id = Uuid::uuid7()->toString();
        $envelope = $writer->buildEnvelope($id, $event, 'comms', 'intra_account', $access->scope->accountId,
            $access->companyId, 'company', $access->companyId, 'human', $access->actorId,
            $access->scope->activeRoleId, $stream, $sequence, $sequence, null, $payload);
        if ($writer->write($db, $envelope, [OutboundWebhookOutboxConsumer::CONSUMER])->eventId !== $id) {
            throw new LogicException('Comms outbox did not return the expected event ID.');
        }
    }
}
