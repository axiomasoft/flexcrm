<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions;

use FlexChassis\Outbox\Routing\OutboxConsumerNames;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityDiscussionEvents;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Ramsey\Uuid\Uuid;

final readonly class PgEntityDiscussionEvents implements EntityDiscussionEvents
{
    private const string WEBHOOK_OUTBOUND_CONSUMER = 'audit.webhook_outbound';

    public function __construct(
        private DatabaseManager $database,
        private OutboxConsumerNames $consumerRouting = new OutboxConsumerNames(aliases: ['webhook_outbound' => self::WEBHOOK_OUTBOUND_CONSUMER]),
    ) {}

    public function enqueue(MessengerAccess $access, string $event, string $stream, int $sequence, array $payload): void
    {
        $db = $this->database->connection('pgsql');
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Comms outbox writes require a transaction.');
        }
        $writer = new OutboxWriter(rejectFloats: true);
        $id = Uuid::uuid7()->toString();
        $envelope = $writer->buildEnvelope($id, $event, 'messenger', 'intra_account', $access->scope->accountId,
            $access->companyId, 'company', $access->companyId, 'human', $access->actorId,
            $access->scope->activeRoleId, $stream, $sequence, $sequence,
            '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00', $payload);
        $consumer = $this->consumerRouting->resolve('webhook_outbound', self::WEBHOOK_OUTBOUND_CONSUMER) ?? self::WEBHOOK_OUTBOUND_CONSUMER;
        if ($writer->write($db, $envelope, [$consumer])->eventId !== $id) {
            throw new LogicException('Comms outbox did not return the expected event ID.');
        }
    }
}
