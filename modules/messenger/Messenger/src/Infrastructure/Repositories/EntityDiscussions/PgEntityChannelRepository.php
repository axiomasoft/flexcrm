<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use Illuminate\Database\DatabaseManager;

final readonly class PgEntityChannelRepository implements EntityChannelRepository
{
    public function __construct(private DatabaseManager $database) {}

    public function find(string $company, EntityReference $entity, bool $lockForShare = false): ?EntityChannel
    {
        $query = $this->database->connection('pgsql')->table('messenger.msg_entity_channels')
            ->useWritePdo()->where('company_id', $company)->where('entity_type', $entity->type)->where('entity_id', $entity->id);
        if ($lockForShare) {
            $query->lock('FOR SHARE');
        }
        $row = $query->first(['chatom_channel_id', 'acl_version', 'status', 'last_message_seq', 'channel_mode', 'merged_into_entity_type', 'merged_into_entity_id']);

        return $row === null ? null : self::channel($row);
    }

    public function existsBatch(string $company, array $entities): array
    {
        $refs = [];
        foreach ($entities as $entity) {
            $refs[$entity->key()] = ['type' => $entity->type, 'id' => $entity->id];
        }
        $rows = $this->database->connection('pgsql')->select(<<<'SQL'
            SELECT channel.entity_type, channel.entity_id
            FROM pg_catalog.jsonb_to_recordset(?::jsonb) AS entity(type text, id uuid)
            JOIN messenger.msg_entity_channels AS channel ON channel.entity_type = entity.type AND channel.entity_id = entity.id
            WHERE channel.company_id = ? AND channel.status <> 'erased'
            SQL, [json_encode(array_values($refs), JSON_THROW_ON_ERROR), $company], useReadPdo: false);
        $results = array_fill_keys(array_keys($refs), false);
        foreach ($rows as $row) {
            $results[$row->entity_type.':'.$row->entity_id] = true;
        }

        return $results;
    }

    public function lockProvisioning(string $company, EntityReference $entity): void
    {
        $this->database->connection('pgsql')->selectOne(
            'SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ["comms:ent_ch:{$company}:entity_discussions:".$entity->key()],
            useReadPdo: false,
        );
    }

    public function create(string $company, EntityReference $entity, string $channelId): EntityChannel
    {
        $row = $this->database->connection('pgsql')->selectOne(<<<'SQL'
            INSERT INTO messenger.msg_entity_channels (company_id, entity_type, entity_id, chatom_channel_id)
            VALUES (?, ?, ?, ?)
            ON CONFLICT (company_id, space_key, entity_type, entity_id) DO SELECT
            RETURNING WITH (OLD AS prior) id, chatom_channel_id, acl_version, (prior.id IS NULL) AS created
            SQL, [$company, $entity->type, $entity->id, $channelId], useReadPdo: false);

        if ($row === null || !in_array($row->created, [true, 't', 1, '1'], true)) {
            // A writer outside the lock protocol won. Roll back the vendor channel as well.
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.entity_provisioning_conflict', 'Entity channel provisioning conflict.', legacyCode: 'entity_provisioning_conflict');
        }

        return new EntityChannel($row->chatom_channel_id, (int) $row->acl_version, 'active');
    }

    public function rotate(string $company, EntityReference $entity, string $user, int $expectedVersion): ?int
    {
        $db = $this->database->connection('pgsql');
        $row = $db->selectOne(<<<'SQL'
            UPDATE messenger.msg_entity_channels
            SET acl_version = acl_version + 1
            WHERE company_id = ? AND entity_type = ? AND entity_id = ? AND acl_version = ?
            RETURNING chatom_channel_id, acl_version
            SQL, [$company, $entity->type, $entity->id, $expectedVersion], useReadPdo: false);

        if ($row === null) {
            return null;
        }
        $db->statement(<<<'SQL'
            INSERT INTO messenger.msg_entity_subscriptions
                (company_id, chatom_channel_id, user_id, subscription_reason, is_following, binding_state, last_acl_version)
            VALUES (?, ?, ?, 'manual', false, 'revoked', ?)
            ON CONFLICT (company_id, chatom_channel_id, user_id) DO UPDATE SET
                binding_state = 'revoked', is_following = false,
                last_acl_version = GREATEST(last_acl_version, EXCLUDED.last_acl_version)
            SQL, [$company, $row->chatom_channel_id, $user, (int) $row->acl_version]);

        return (int) $row->acl_version;
    }

    public function recordMessage(string $company, EntityReference $entity, EntityChannel $channel, array $message): bool
    {
        $db = $this->database->connection('pgsql');
        $inserted = $db->affectingStatement(<<<'SQL'
            INSERT INTO messenger.msg_search_index
                (message_id, company_id, space_key, chatom_channel_id, entity_type, entity_id, sender_id,
                 visibility_scope, message_visibility, body_normalized, message_created_at)
            VALUES (?, ?, 'entity_discussions', ?, ?, ?, ?, 'company_private', 'internal_team', ?, ?)
            ON CONFLICT (message_id) DO NOTHING
            SQL, [$message['id'], $company, $channel->channelId, $entity->type, $entity->id, $message['sender_id'],
            mb_strtolower($message['body']), $message['created_at']]);
        if ($inserted === 0) {
            return false;
        }
        $db->update(<<<'SQL'
            UPDATE messenger.msg_entity_channels SET
                last_message_seq = GREATEST(last_message_seq, ?),
                last_message_at = GREATEST(last_message_at, ?::timestamptz),
                active_msg_count = active_msg_count + 1
            WHERE company_id = ? AND chatom_channel_id = ?
            SQL, [$message['position'], $message['created_at'], $company, $channel->channelId]);

        return true;
    }

    public function markReadOnlyMerged(string $company, EntityReference $source, string $targetTypeKey, string $targetId): ?EntityChannel
    {
        // CF-15: only the channel mode flips; no message, search row or subscription is copied to the target.
        $row = $this->database->connection('pgsql')->selectOne(<<<'SQL'
            UPDATE messenger.msg_entity_channels
               SET channel_mode = 'read_only_merged', merged_into_entity_type = ?, merged_into_entity_id = ?::uuid
             WHERE company_id = ? AND entity_type = ? AND entity_id = ?
               AND (channel_mode = 'normal' OR (merged_into_entity_type = ? AND merged_into_entity_id = ?::uuid))
            RETURNING chatom_channel_id, acl_version, status, last_message_seq, channel_mode,
                      merged_into_entity_type, merged_into_entity_id
            SQL, [$targetTypeKey, $targetId, $company, $source->type, $source->id, $targetTypeKey, $targetId], useReadPdo: false);
        if ($row === null) {
            $existing = $this->find($company, $source);
            if ($existing !== null && $existing->isReadOnlyMerged()) {
                throw new DomainProblem(ProblemCategory::Conflict, 'messenger.channel_already_merged', 'Entity discussion channel was already merged into another entity.');
            }

            return $existing;
        }

        return self::channel($row);
    }

    private static function channel(object $row): EntityChannel
    {
        return new EntityChannel(
            (string) $row->chatom_channel_id,
            (int) $row->acl_version,
            (string) $row->status,
            (int) $row->last_message_seq,
            (string) ($row->channel_mode ?? 'normal'),
            isset($row->merged_into_entity_type) ? (string) $row->merged_into_entity_type : null,
            isset($row->merged_into_entity_id) ? (string) $row->merged_into_entity_id : null,
        );
    }
}
