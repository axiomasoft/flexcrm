<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions;

use FlexChassis\Outbox\Writer\OutboxWriter;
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
        ['canonical' => $json, 'digest' => $digest] = (new OutboxWriter(rejectFloats: true))->canonicalizePayload($payload);
        $row = $db->selectOne(<<<'SQL'
            SELECT integration.enqueue_outbox_v1(
                ?, 'comms', 'intra_account', ?, ?, ?, ?, ?, 'company', ?, 'human', ?, ?, ?, ?::jsonb, ?
            ) AS event_id
            SQL, [(string) Uuid::uuid7(), $event, $stream, $sequence, $access->scope->accountId, $access->companyId,
            $access->companyId, $access->actorId, $access->scope->activeRoleId, $sequence, $json, $digest], useReadPdo: false);
        if ($row === null) {
            throw new LogicException('Comms outbox did not return an event ID.');
        }
    }
}
