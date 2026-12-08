<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use DateTimeInterface;
use FlexCrm\Modules\Messenger\Application\Ports\AgentReplyRetention;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgAgentReplyRetention implements AgentReplyRetention
{
    public function __construct(private DatabaseManager $database) {}

    public function deleteChanges(string $space, DateTimeInterface $cutoff, int $limit): int
    {
        $prefix = $this->prefix($space);
        $database = $this->database->connection('pgsql');
        $removed = $this->pruneRegistered($space, true, $cutoff, $limit);
        if ($removed !== null) {
            return $removed;
        }

        return $database->affectingStatement("
            WITH expired AS (
                SELECT change.id FROM {$prefix}_agent_reply_changes AS change
                JOIN {$prefix}_agent_reply_slots AS slot ON slot.id = change.slot_id
                WHERE change.state = 'committed' AND change.updated_at < ? AND slot.state = 'committed'
                ORDER BY change.updated_at, change.id LIMIT ? FOR UPDATE OF change SKIP LOCKED
            )
            DELETE FROM {$prefix}_agent_reply_changes AS change USING expired WHERE change.id = expired.id
            ", [$cutoff, $limit]);
    }

    public function deleteSlots(string $space, DateTimeInterface $cutoff, int $limit): int
    {
        $prefix = $this->prefix($space);
        $database = $this->database->connection('pgsql');
        $removed = $this->pruneRegistered($space, false, $cutoff, $limit);
        if ($removed !== null) {
            return $removed;
        }

        // A remaining change makes the slot ineligible. FK RESTRICT is the final concurrency guard.
        return $database->affectingStatement("
            WITH expired AS (
                SELECT slot.id FROM {$prefix}_agent_reply_slots AS slot
                WHERE slot.state = 'committed' AND slot.updated_at < ? AND NOT EXISTS (
                    SELECT 1 FROM {$prefix}_agent_reply_changes AS change WHERE change.slot_id = slot.id
                )
                ORDER BY slot.updated_at, slot.id LIMIT ? FOR UPDATE OF slot SKIP LOCKED
            )
            DELETE FROM {$prefix}_agent_reply_slots AS slot USING expired WHERE slot.id = expired.id
            ", [$cutoff, $limit]);
    }

    private function pruneRegistered(string $space, bool $changes, DateTimeInterface $cutoff, int $limit): ?int
    {
        $db = $this->database->connection('pgsql');
        if ($db->scalar("SELECT to_regprocedure('messenger.prune_agent_replies_v1(text,boolean,timestamptz,integer)')::text") === null) {
            return null;
        }

        return (int) $db->scalar('SELECT messenger.prune_agent_replies_v1(?, ?::boolean, ?::timestamptz, ?::integer)',
            [$space, $changes ? 'true' : 'false', $cutoff->format(DATE_ATOM), $limit]);
    }

    private function prefix(string $space): string
    {
        $database = $this->database->connection('pgsql');
        if ($database->transactionLevel() !== 0 || $database->getConfig('username') !== 'messenger_worker') {
            throw new LogicException('Reply retention requires the Comms worker outside a transaction.');
        }

        return match ($space) {
            'default' => 'messenger.chatom_msg',
            'entity_discussions' => 'messenger.chatom_ent',
            'omnichannel' => 'messenger.chatom_omni',
            default => throw new LogicException('Unexpected Chatom retention space.'),
        };
    }
}
