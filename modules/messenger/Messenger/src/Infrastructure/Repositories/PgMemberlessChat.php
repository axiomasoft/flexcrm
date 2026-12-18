<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use Chatom\Documents\Data\MessageDocument;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Infrastructure\Workspace\Discussions;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgMemberlessChat implements SpaceChatGateway
{
    private const array MESSAGE_FIELDS = [
        'id', 'channel_id', 'sender_id', 'sender_type', 'body', 'position',
        'client_message_id', 'reply_to_id', 'extra_data', 'created_at', 'revision', 'edited_at', 'deleted_at', 'reaction_summary',
    ];
    public function __construct(private DatabaseManager $database) {}

    public function createEntityChannel(string $actorId, ?string $company = null, ?EntityReference $entity = null): string
    {
        if ($company !== null && $entity !== null && ($entity->type === 'task' || ($entity->type === 'company' && $entity->id === $company))) {
            Discussions::ensureBoundChannel($this->connection(), $company, $actorId, $entity->type, $entity->id);

            return $entity->id;
        }
        $row = $this->connection()->selectOne(<<<'SQL'
            INSERT INTO messenger.chatom_ent_channels (id, type, created_by_type, created_by_id, created_at, updated_at)
            VALUES (pg_catalog.uuidv7(), 'entity_bound', 'user', ?, now(), now())
            RETURNING id
            SQL, [$actorId], useReadPdo: false);

        return $row->id;
    }

    public function history(string $space, string $channelId, ?string $cursor, ?string $actorId = null): array
    {
        [, $messages] = $this->tables($space);
        $query = $this->connection()->table($messages)->useWritePdo()->where('channel_id', $channelId)
            ->whereIn('status', ['sent', 'delivered', 'read'])->orderByDesc('position')->limit(51);
        if ($space !== 'entity_discussions') {
            $query->whereNull('deleted_at');
        }
        if ($cursor !== null) {
            $position = filter_var($cursor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($position === false) {
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Cursor validation failed.', legacyCode: 'validation_failed');
            }
            $query->where('position', '<', $position);
        }
        $rows = $query->get(self::MESSAGE_FIELDS)->all();
        $items = array_map(fn ($row) => $this->projectForActor($space, $row, $actorId), array_slice($rows, 0, 50));

        return ['items' => $items, 'next_cursor' => count($rows) > 50 ? (string) $items[49]['position'] : null];
    }

    /** A history search uses the current message row, within the caller's subject ACL transaction. */
    public function search(string $space, string $channelId, string $actorId, string $text, ?string $cursor): array
    {
        [, $messages] = $this->tables($space);
        $query = $this->connection()->table($messages)->useWritePdo()->where('channel_id', $channelId)
            ->whereNull('deleted_at')->whereIn('status', ['sent', 'delivered', 'read'])
            ->whereRaw('pg_catalog.strpos(pg_catalog.lower(body), pg_catalog.lower(?)) > 0', [$text])
            ->orderByDesc('position')->limit(51);
        if ($cursor !== null) {
            $position = filter_var($cursor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($position === false) {
                throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Cursor validation failed.');
            }
            $query->where('position', '<', $position);
        }
        $rows = $query->get(self::MESSAGE_FIELDS)->all();
        $items = array_map(fn ($row) => $this->projectForActor($space, $row, $actorId), array_slice($rows, 0, 50));
        foreach ($items as &$item) {
            if ($item['sender_type'] !== 'user' || $item['sender_id'] !== $actorId) {
                unset($item['client_message_id']);
            }
        }
        unset($item);

        return ['items' => $items, 'next_cursor' => count($rows) > 50 ? (string) $items[49]['position'] : null];
    }

    public function edit(string $space, string $channelId, string $actorId, string $messageId, string $body, int $revision): array
    {
        $db = $this->connection();
        [, $messages] = $this->tables($space);
        $row = $this->editableMessage($space, $channelId, $actorId, $messageId, $revision);
        $db->table($messages)->where('id', $messageId)->update([
            'body' => $body,
            'content' => json_encode(MessageDocument::fromPlainText($body)->toArray(), JSON_THROW_ON_ERROR),
            'revision' => $revision + 1, 'edited_at' => now(), 'updated_at' => now(),
        ]);
        $db->table('messenger.msg_search_index')->where('space_key', $space)->where('chatom_channel_id', $channelId)
            ->where('message_id', $messageId)->update(['body_normalized' => mb_strtolower($body)]);
        $row->body = $body;
        $row->revision = $revision + 1;
        $row->edited_at = now()->toAtomString();

        return $this->projectForActor($space, $row, $actorId);
    }

    public function remove(string $space, string $channelId, string $actorId, string $messageId, int $revision): void
    {
        $db = $this->connection();
        [, $messages] = $this->tables($space);
        $this->editableMessage($space, $channelId, $actorId, $messageId, $revision);
        // Retain the source under the existing custody policy; the API projects a neutral tombstone.
        $db->table($messages)->where('id', $messageId)->update([
            'deleted_at' => now(), 'updated_at' => now(), 'revision' => $revision + 1,
        ]);
        $db->table('messenger.msg_search_index')->where('space_key', $space)->where('chatom_channel_id', $channelId)
            ->where('message_id', $messageId)->delete();
        if ($space === 'entity_discussions') {
            $db->table('messenger.entity_channels')->where('chatom_channel_id', $channelId)->where('active_msg_count', '>', 0)->decrement('active_msg_count');
        }
    }

    public function message(string $space, string $channelId, string $actorId, string $messageId): array
    {
        [, $messages] = $this->tables($space);
        $row = $this->connection()->table($messages)->where(['channel_id' => $channelId, 'id' => $messageId])
            ->whereNull('deleted_at')->whereIn('status', ['sent', 'delivered', 'read'])->first(self::MESSAGE_FIELDS);
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message not found.');
        }
        return $this->projectForActor($space, $row, $actorId);
    }

    public function setReaction(string $space, string $channelId, string $actorId, string $messageId, string $emoji, bool $present): array
    {
        if ($space !== 'entity_discussions') {
            throw new LogicException('Reactions require the entity discussion space.');
        }
        [$channels, $messages] = $this->tables($space);
        $db = $this->connection();
        $channel = $db->table($channels)->where('id', $channelId)->whereNull('deleted_at')->whereNull('archived_at')
            ->whereNull('locked_at')->where('frozen', false)->lockForUpdate()->first(['id']);
        if ($channel === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
        }
        $row = $db->table($messages)->where(['id' => $messageId, 'channel_id' => $channelId])->whereNull('deleted_at')
            ->whereIn('status', ['sent', 'delivered', 'read'])->lockForUpdate()->first(self::MESSAGE_FIELDS);
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message not found.');
        }
        $table = 'messenger.chatom_ent_reactions';
        $key = ['message_id' => $messageId, 'actor_type' => 'user', 'actor_id' => $actorId, 'emoji' => $emoji];
        if ($present) {
            $db->table($table)->insertOrIgnore($key + ['id' => (string) \Illuminate\Support\Str::uuid7(), 'created_at' => now()]);
        } else {
            $db->table($table)->where($key)->delete();
        }
        $counts = $db->table($table)->where('message_id', $messageId)->groupBy('emoji')->selectRaw('emoji, count(*) AS total')->pluck('total', 'emoji')->all();
        $row->reaction_summary = $counts === [] ? null : json_encode(array_map('intval', $counts), JSON_THROW_ON_ERROR);
        $db->table($messages)->where('id', $messageId)->update(['reaction_summary' => $row->reaction_summary]);
        return $this->projectForActor($space, $row, $actorId);
    }

    private function projectForActor(string $space, object $row, ?string $actor): array
    {
        $message = $this->project($row);
        if ($space === 'entity_discussions' && $actor !== null && !$message['deleted']) {
            $message['own_reactions'] = $this->connection()->table('messenger.chatom_ent_reactions')
                ->where(['message_id' => $row->id, 'actor_type' => 'user', 'actor_id' => $actor])->pluck('emoji')->all();
        }
        if ($actor !== null && ($row->sender_id !== $actor || $row->sender_type !== 'user')) {
            unset($message['client_message_id']);
        }
        return $message;
    }

    private function editableMessage(string $space, string $channelId, string $actorId, string $messageId, int $revision): object
    {
        [$channels, $messages] = $this->tables($space);
        $db = $this->connection();
        $active = $db->table($channels)->useWritePdo()->where('id', $channelId)->whereNull('deleted_at')
            ->whereNull('archived_at')->whereNull('locked_at')->where('frozen', false)->lockForUpdate()->first(['id']);
        if ($active === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
        }
        $row = $db->table($messages)->useWritePdo()->where('channel_id', $channelId)->where('id', $messageId)
            ->where('sender_type', 'user')->where('sender_id', $actorId)->whereIn('status', ['sent', 'delivered', 'read'])
            ->where('type', 'regular')->lockForUpdate()->first(self::MESSAGE_FIELDS);
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message not found.');
        }
        if ((int) $row->revision !== $revision || $row->deleted_at !== null) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.message_revision_conflict', 'Message revision conflict.');
        }

        return $row;
    }

    public function sendToSpace(string $space, string $actorId, string $channelId, string $body, string $clientId, array $metadata = [], ?string $replyTo = null): array
    {
        [$channels, $messages] = $this->tables($space);
        $db = $this->connection();
        $channel = $db->table($channels)->useWritePdo()->where('id', $channelId)->whereNull('deleted_at')
            ->whereNull('archived_at')->whereNull('locked_at')->where('frozen', false)->lockForUpdate()
            ->first(['next_message_position']);
        if ($channel === null) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.channel_unavailable', 'Channel is unavailable.', legacyCode: 'channel_unavailable');
        }

        $existing = $db->table($messages)->useWritePdo()->where('channel_id', $channelId)->where('sender_type', 'user')
            ->where('sender_id', $actorId)->where('client_message_id', $clientId)
            ->first([...self::MESSAGE_FIELDS, 'status']);
        if ($existing !== null) {
            if ($existing->deleted_at !== null || !in_array($existing->status, ['sent', 'delivered', 'read'], true) || $existing->body !== $body || $existing->reply_to_id !== $replyTo) {
                throw new DomainProblem(ProblemCategory::Conflict, 'messenger.message_replay_conflict', 'Message client_message_id replay conflict.', legacyCode: 'message_replay_conflict');
            }

            return $this->project($existing);
        }

        if ($replyTo !== null && $db->table($messages)->where('id', $replyTo)->where('channel_id', $channelId)
            ->whereNull('deleted_at')->whereIn('status', ['sent', 'delivered', 'read'])->lock('FOR SHARE')->first(['id']) === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message not found.');
        }

        $document = MessageDocument::fromPlainText($body)->toArray();
        if (isset($metadata['content']['kind'])) {
            $document['kind'] = $metadata['content']['kind'];
        }
        // Table identifiers come exclusively from the closed space map.
        $message = $db->selectOne(<<<SQL
            INSERT INTO {$messages} (id, channel_id, position, position_source, sender_type, sender_id, type, status,
                silent, content, body, client_message_id, extra_data, reply_to_id, created_at, updated_at)
            VALUES (pg_catalog.uuidv7(), ?, ?, 'commit', 'user', ?, 'regular', 'sent', true, ?::json, ?, ?, ?::json, ?, now(), now())
            RETURNING id, channel_id, sender_id, sender_type, body, position, client_message_id, reply_to_id, extra_data, created_at, revision, edited_at, deleted_at, reaction_summary
            SQL, [$channelId, (int) $channel->next_message_position + 1, $actorId, json_encode($document, JSON_THROW_ON_ERROR),
            $body, $clientId, $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR), $replyTo], useReadPdo: false);
        $db->table($channels)->where('id', $channelId)->update([
            'next_message_position' => $message->position, 'last_message_id' => $message->id,
            'last_message_at' => $message->created_at, 'updated_at' => $message->created_at,
        ]);

        return $this->project($message);
    }

    private function connection(): Connection
    {
        $db = $this->database->connection('pgsql');
        Discussions::assertTransaction($db);

        return $db;
    }

    private function tables(string $space): array
    {
        return match ($space) {
            'entity_discussions' => ['messenger.chatom_ent_channels', 'messenger.chatom_ent_messages'],
            'omnichannel' => ['messenger.chatom_omni_channels', 'messenger.chatom_omni_messages'],
            default => throw new LogicException('Unknown memberless Chatom space.'),
        };
    }

    private function project(object $row): array
    {
        $deleted = $row->deleted_at !== null;

        return [
            'id' => $row->id, 'channel_id' => $row->channel_id, 'sender_id' => $row->sender_id,
            'sender_type' => $row->sender_type, 'client_message_id' => $deleted ? null : $row->client_message_id,
            'reply_to_id' => $deleted ? null : $row->reply_to_id, 'body' => $deleted ? '' : $row->body,
            'position' => (int) $row->position, 'created_at' => $row->created_at, 'revision' => (int) $row->revision,
            'edited_at' => $row->edited_at, 'deleted' => $deleted,
            'reaction_summary' => $deleted || $row->reaction_summary === null ? null : json_decode($row->reaction_summary, true, 8, JSON_THROW_ON_ERROR),
            'metadata' => $deleted || $row->extra_data === null ? [] : json_decode($row->extra_data, true, 8, JSON_THROW_ON_ERROR),
        ];
    }
}
